<?php

namespace App\Connectors\Brightpearl;

use App\Connectors\Support\PlansProductUpdates;

/**
 * Brings the selling price of products that are in Brightpearl already in line with the source. Only the price
 * for one unit on the selling price list is changed; its other quantity breaks and the other price lists stay.
 *
 * Nothing else is updated on purpose: changing a product itself means sending Brightpearl the whole product, and
 * without a real account to try that on, it could wipe details the wizard never read.
 */
trait UpdatesBrightpearlProducts
{
    use PlansProductUpdates;

    public function updateTerms(): array
    {
        return [
            'changes' => 'the selling price only',
            'kept' => 'Names, descriptions, barcodes, weights, stock, cost and other price breaks stay as they are.',
            'public' => false,
        ];
    }

    protected function platformName(): string
    {
        return 'Brightpearl';
    }

    protected function heldProducts(array $skus): array
    {
        $list = $this->firstList('SELL');
        if ($list === null) {
            throw new \App\Connectors\ConnectorException('Brightpearl has no selling price list, so prices cannot be updated.');
        }

        $found = [];
        foreach (array_unique(array_filter($skus, 'strlen')) as $sku) {
            foreach ($this->searchRows('product-service/product-search', ['SKU' => $sku], 50) as $row) {
                // The filter is checked, never trusted: only an exact SKU counts.
                if (strcasecmp((string) ($row['SKU'] ?? ''), $sku) === 0) {
                    $id = (string) (int) $row['productId'];
                    $found[strtolower($sku)][$id] = ['product_id' => $id, 'variant_id' => $id, 'options' => 1, 'title' => (string) ($row['productName'] ?? ''),
                        'raw' => ['sku' => (string) $row['SKU'], 'list' => (int) $list['id']]];
                }
            }
        }

        // What each sells for now, with any other quantity breaks, which have to be sent back unchanged.
        $ids = array_values(array_unique(array_merge([], ...array_values(array_map(fn ($m) => array_keys($m), $found)))));
        $prices = [];
        foreach (array_chunk($ids, self::GET_CHUNK) as $chunk) {
            foreach ((array) $this->get('product-service/product-price/'.implode(',', $chunk).'/price-list/'.$list['id']) as $row) {
                if (isset($row['productId'])) {
                    $prices[(string) $row['productId']] = (array) ($row['quantityPrice'] ?? []);
                }
            }
        }

        return array_map(fn (array $matches) => array_values(array_map(function (array $held) use ($prices) {
            $held['raw']['prices'] = $prices[$held['product_id']] ?? [];

            return $held;
        }, $matches)), $found);
    }

    protected function productChanges(array $record, array $held, string $title, array $mapping): array
    {
        return [[], []];
    }

    protected function variantChanges(array $record, array $held): array
    {
        $now = (float) ($held['raw']['prices']['1'] ?? 0);
        $change = $this->priceChange($record['price'] ?? null, $now);

        return $change === null ? [[], []] : [
            ['sku' => $held['raw']['sku'], 'priceListId' => $held['raw']['list'],
                'quantityPrice' => array_replace($held['raw']['prices'], [1 => number_format((float) $record['price'], 4, '.', '')])],
            [$change],
        ];
    }

    public function update(array $decision): string
    {
        $apply = $decision['apply'];
        $this->send('PUT', "product-service/product-price/{$apply['product_id']}/price-list", [], ['priceLists' => [$apply['variant']]]);

        return $apply['product_id'];
    }
}
