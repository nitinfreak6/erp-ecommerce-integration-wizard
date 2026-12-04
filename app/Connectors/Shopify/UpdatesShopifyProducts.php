<?php

namespace App\Connectors\Shopify;

use App\Connectors\ConnectorException;
use App\Connectors\Support\PlansProductUpdates;

/**
 * Brings products that are in the shop already in line with the source: name, description, vendor and matched
 * category of the product; price, barcode, weight and tariff code of the variant with the SKU. Stock, pictures
 * and whether the product is published are never touched. The shared rules are in PlansProductUpdates.
 */
trait UpdatesShopifyProducts
{
    use PlansProductUpdates;

    public function updateTerms(): array
    {
        return [
            'changes' => 'the name, description, price, vendor, barcode, weight, HS code and your matched category (where your source has them)',
            'kept' => 'Stock, pictures and published or draft stay as they are.',
            'public' => true,
        ];
    }

    protected function platformName(): string
    {
        return 'Shopify';
    }

    public function update(array $decision): string
    {
        $apply = $decision['apply'];
        $changed = false;

        if ($apply['product'] !== []) {
            $this->throwUserErrors($this->gql(
                'mutation ($product: ProductUpdateInput!) { productUpdate(product: $product) { product { id } userErrors { field message } } }',
                ['product' => ['id' => $apply['product_id']] + $apply['product']],
            )['productUpdate'] ?? []);
            $changed = true;
        }

        if ($apply['variant'] !== []) {
            try {
                $this->throwUserErrors($this->gql(
                    'mutation ($productId: ID!, $variants: [ProductVariantsBulkInput!]!) { productVariantsBulkUpdate(productId: $productId, variants: $variants) { userErrors { field message } } }',
                    ['productId' => $apply['product_id'], 'variants' => [['id' => $apply['variant_id']] + $apply['variant']]],
                )['productVariantsBulkUpdate'] ?? []);
            } catch (ConnectorException $e) {
                // Say exactly how far it got: the product's own fields are saved separately.
                throw $changed
                    ? new ConnectorException('Only partly updated: the product details changed, but the price, barcode, weight or HS code did not. '.$e->getMessage())
                    : $e;
            }
        }

        return $this->numericId($apply['product_id']);
    }

    protected function heldProducts(array $skus): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique(array_filter($skus, 'strlen'))), 40) as $chunk) {
            $search = implode(' OR ', array_map(fn (string $s) => 'sku:"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $s).'"', $chunk));
            $asked = array_map('strtolower', $chunk);
            $after = null;
            for ($page = 0; $page < 10; $page++) {
                $data = $this->gql(<<<'GQL'
                    query ($q: String!, $after: String) {
                      productVariants(first: 50, after: $after, query: $q) {
                        nodes {
                          id sku price barcode
                          inventoryItem { harmonizedSystemCode measurement { weight { value unit } } }
                          product { id title descriptionHtml vendor category { id fullName } variantsCount { count } }
                        }
                        pageInfo { hasNextPage endCursor }
                      }
                    }
                    GQL, ['q' => $search, 'after' => $after])['productVariants'] ?? [];

                foreach ($data['nodes'] ?? [] as $node) {
                    $sku = strtolower((string) ($node['sku'] ?? ''));
                    // The search is fuzzy; only an exact SKU counts.
                    if (in_array($sku, $asked, true)) {
                        $found[$sku][(string) $node['id']] = [
                            'product_id' => (string) $node['product']['id'], 'variant_id' => (string) $node['id'],
                            'options' => (int) ($node['product']['variantsCount']['count'] ?? 1), 'title' => (string) ($node['product']['title'] ?? ''), 'raw' => $node,
                        ];
                    }
                }
                if (! ($data['pageInfo']['hasNextPage'] ?? false)) {
                    break;
                }
                $after = $data['pageInfo']['endCursor'] ?? null;
            }
        }

        return array_map('array_values', $found);
    }

    protected function productChanges(array $record, array $held, string $title, array $mapping): array
    {
        $product = $held['raw']['product'];
        $input = $changes = [];
        $set = function (string $field, string $value, ?array $change) use (&$input, &$changes) {
            if ($change !== null) {
                $input[$field] = $value;
                $changes[] = $change;
            }
        };

        $title = mb_substr(trim($title), 0, 255);
        $set('title', $title, $this->nameChange($title, (string) ($product['title'] ?? '')));

        $html = (string) ($record['description_html'] ?? (filled($record['description'] ?? null) ? nl2br(e($record['description'])) : ''));
        $set('descriptionHtml', $html, $this->descriptionChange($html, (string) ($product['descriptionHtml'] ?? ''), formatted: isset($record['description_html'])));

        $vendor = mb_substr(trim((string) ($record['vendor'] ?? '')), 0, 255);
        $set('vendor', $vendor, $vendor !== '' && $vendor !== trim((string) ($product['vendor'] ?? ''))
            ? $this->changed('Vendor', (string) ($product['vendor'] ?? ''), $vendor) : null);

        $match = $this->matchedCategory($record, $mapping);
        if ($match !== null) {
            $set('category', $match['id'], $match['id'] !== ($product['category']['id'] ?? null)
                ? ['label' => 'Category', 'from' => (string) ($product['category']['fullName'] ?? '(empty)'), 'to' => $match['name']] : null);
        }

        return [$input, $changes];
    }

    protected function variantChanges(array $record, array $held): array
    {
        $variant = $held['raw'];
        $input = $item = $changes = [];

        if ($change = $this->priceChange($record['price'] ?? null, $variant['price'] ?? null)) {
            $input['price'] = $change['to'];
            $changes[] = $change;
        }
        if ($change = $this->barcodeChange($record['barcode'] ?? null, $variant['barcode'] ?? null)) {
            $input['barcode'] = trim((string) $record['barcode']);
            $changes[] = $change;
        }

        $stored = $variant['inventoryItem']['measurement']['weight'] ?? null;
        $kilos = is_array($stored) ? (float) ($stored['value'] ?? 0) * (self::KG[$stored['unit'] ?? ''] ?? 1.0) : 0.0;
        if ($change = $this->weightChange($record['weight'] ?? null, $kilos)) {
            $item['measurement'] = ['weight' => ['value' => (float) $record['weight'], 'unit' => 'KILOGRAMS']];
            $changes[] = $change;
        }

        $code = $this->tariffCode($record);
        $existing = preg_replace('/[\s.\-]/', '', (string) ($variant['inventoryItem']['harmonizedSystemCode'] ?? ''));
        if ($code !== null && $code !== $existing) {
            $item['harmonizedSystemCode'] = $code;
            $changes[] = $this->changed('HS code', $existing, $code);
        }

        if ($item !== []) {
            $input['inventoryItem'] = $item;
        }

        return [$input, $changes];
    }
}
