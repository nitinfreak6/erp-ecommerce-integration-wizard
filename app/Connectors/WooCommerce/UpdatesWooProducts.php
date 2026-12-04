<?php

namespace App\Connectors\WooCommerce;

use App\Connectors\ConnectorException;
use App\Connectors\Support\PlansProductUpdates;

/**
 * Brings products that are in the shop already in line with the source: name and description of the product;
 * regular price, GTIN and weight of the product or variation with the SKU. A sale price, stock, pictures,
 * categories and whether the product is published are never touched. The shared rules are in PlansProductUpdates.
 */
trait UpdatesWooProducts
{
    use PlansProductUpdates;

    public function updateTerms(): array
    {
        return [
            'changes' => 'the name, description, regular price, barcode and weight',
            'kept' => 'Stock, pictures, categories, sale prices and published or draft stay as they are.',
            'public' => true,
        ];
    }

    protected function platformName(): string
    {
        return 'WooCommerce';
    }

    protected function heldProducts(array $skus): array
    {
        $found = $parents = [];
        foreach (array_chunk(array_values(array_unique(array_filter($skus, 'strlen'))), 50) as $chunk) {
            $asked = array_map('strtolower', $chunk);
            for ($page = 1; $page <= self::MAX_PAGES; $page++) {
                $rows = $this->json($this->send('GET', 'products', ['sku' => implode(',', $chunk), 'per_page' => 100, 'page' => $page]));
                foreach ($rows as $row) {
                    $sku = strtolower((string) ($row['sku'] ?? ''));
                    if (! in_array($sku, $asked, true)) {
                        continue;   // only an exact SKU counts
                    }
                    $parentId = ($row['type'] ?? '') === 'variation' ? (int) ($row['parent_id'] ?? 0) : 0;
                    $parent = null;
                    if ($parentId > 0) {
                        $parent = $parents[$parentId] ??= $this->json($this->send('GET', "products/{$parentId}"));
                    }
                    $whole = $parent ?? $row;
                    $found[$sku][(string) $row['id']] = [
                        'product_id' => (string) ($parentId ?: $row['id']), 'variant_id' => (string) $row['id'],
                        'options' => max(1, count((array) ($whole['variations'] ?? []))), 'title' => (string) ($whole['name'] ?? ''),
                        'raw' => ['own' => $row, 'product' => $whole],
                    ];
                }
                if (count($rows) < 100) {
                    break;
                }
            }
        }

        return array_map('array_values', $found);
    }

    protected function productChanges(array $record, array $held, string $title, array $mapping): array
    {
        $product = $held['raw']['product'];
        $input = $changes = [];

        if ($change = $this->nameChange($title, (string) ($product['name'] ?? ''))) {
            $input['name'] = trim($title);
            $changes[] = $change;
        }
        // The same text createProduct() sends.
        $html = filled($record['description'] ?? null) ? nl2br(e($record['description'])) : '';
        if ($change = $this->descriptionChange($html, (string) ($product['description'] ?? ''))) {
            $input['description'] = $html;
            $changes[] = $change;
        }

        return [$input, $changes];
    }

    protected function variantChanges(array $record, array $held): array
    {
        $own = $held['raw']['own'];
        // A product with options has no price or weight of its own to change: those belong to its variations.
        if (($own['type'] ?? 'simple') === 'variable') {
            return [[], [], 'The price, barcode and weight were left as they are: in WooCommerce this SKU is on a product with variations.'];
        }
        $input = $changes = [];

        if ($change = $this->priceChange($record['price'] ?? null, $own['regular_price'] ?? null)) {
            $input['regular_price'] = $change['to'];
            $changes[] = $change;
        }
        if ($change = $this->barcodeChange($record['barcode'] ?? null, $own['global_unique_id'] ?? null)) {
            $input['global_unique_id'] = trim((string) $record['barcode']);
            $changes[] = $change;
        }
        $kilos = is_numeric($own['weight'] ?? null) ? (float) $own['weight'] * (self::KG[$this->weightUnit()] ?? 1.0) : 0.0;
        // The shop keeps four decimals in its own unit, so a rounding that small is not a change.
        if ($change = $this->weightChange($record['weight'] ?? null, round($kilos, 3) === round((float) ($record['weight'] ?? 0), 3) ? (float) ($record['weight'] ?? 0) : $kilos)) {
            $input['weight'] = $this->weightInStoreUnit($record['weight']);
            $changes[] = $change;
        }

        return [$input, $changes];
    }

    public function update(array $decision): string
    {
        $apply = $decision['apply'];
        $variation = $apply['product_id'] !== $apply['variant_id'];
        $product = $variation ? $apply['product'] : $apply['product'] + $apply['variant'];
        $changed = false;

        if ($product !== []) {
            $this->json($this->send('PUT', "products/{$apply['product_id']}", [], $product));
            $changed = true;
        }
        if ($variation && $apply['variant'] !== []) {
            try {
                $this->json($this->send('PUT', "products/{$apply['product_id']}/variations/{$apply['variant_id']}", [], $apply['variant']));
            } catch (ConnectorException $e) {
                throw $changed
                    ? new ConnectorException('Only partly updated: the product details changed, but the price, barcode or weight did not. '.$e->getMessage())
                    : $e;
            }
        }

        return $apply['variant_id'];
    }
}
