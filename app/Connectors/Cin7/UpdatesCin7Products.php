<?php

namespace App\Connectors\Cin7;

use App\Connectors\Support\PlansProductUpdates;

/**
 * Brings products that are in Cin7 Core already in line with the source: name, description, price tier 1,
 * barcode and weight. Stock, cost, the other price tiers and the category are never touched. Only the fields
 * that differ are sent. The shared rules are in PlansProductUpdates.
 */
trait UpdatesCin7Products
{
    use PlansProductUpdates;

    public function updateTerms(): array
    {
        return [
            'changes' => 'the name, description, price (price tier 1), barcode and weight',
            'kept' => 'Stock, cost, other price tiers and categories stay as they are.',
            'public' => false,
        ];
    }

    protected function platformName(): string
    {
        return 'Cin7 Core';
    }

    protected function heldProducts(array $skus): array
    {
        $asked = array_flip(array_map('strtolower', array_filter($skus, 'strlen')));
        $found = [];
        // One pass over the product list is cheaper than a call per SKU (Cin7 allows 60 calls a minute).
        foreach ($this->rows('product', 'Products', 1000) as $p) {
            $sku = strtolower((string) ($p['SKU'] ?? ''));
            if (isset($asked[$sku])) {
                $found[$sku][] = ['product_id' => (string) $p['ID'], 'variant_id' => (string) $p['ID'], 'options' => 1, 'title' => (string) ($p['Name'] ?? ''), 'raw' => $p];
            }
        }

        return $found;
    }

    protected function productChanges(array $record, array $held, string $title, array $mapping): array
    {
        $input = $changes = [];
        if ($change = $this->nameChange($title, (string) ($held['raw']['Name'] ?? ''))) {
            $input['Name'] = trim($title);
            $changes[] = $change;
        }
        // The same text create() sends.
        $description = (string) ($record['description'] ?? '');
        if ($change = $this->descriptionChange(nl2br(e($description)), (string) ($held['raw']['Description'] ?? ''))) {
            $input['Description'] = $description;
            $changes[] = $change;
        }

        return [$input, $changes];
    }

    protected function variantChanges(array $record, array $held): array
    {
        $p = $held['raw'];
        $input = $changes = [];

        if ($change = $this->priceChange($record['price'] ?? null, $p['PriceTier1'] ?? null)) {
            $input['PriceTier1'] = round((float) $record['price'], 4);
            $changes[] = $change;
        }
        if ($change = $this->barcodeChange($record['barcode'] ?? null, $p['Barcode'] ?? null)) {
            $input['Barcode'] = trim((string) $record['barcode']);
            $changes[] = $change;
        }
        // Weight is written in the unit this product already uses.
        $unit = self::KG[strtolower((string) ($p['WeightUnits'] ?? 'kg'))] ?? 1.0;
        if ($change = $this->weightChange($record['weight'] ?? null, (float) ($p['Weight'] ?? 0) * $unit)) {
            $input['Weight'] = round((float) $record['weight'] / $unit, 4);
            $changes[] = $change;
        }

        return [$input, $changes];
    }

    public function update(array $decision): string
    {
        $apply = $decision['apply'];
        $this->send('PUT', 'product', [], ['ID' => $apply['product_id']] + $apply['product'] + $apply['variant']);

        return $apply['product_id'];
    }
}
