<?php

namespace App\Connectors\Odoo;

use App\Connectors\ConnectorException;
use App\Connectors\Support\PlansProductUpdates;

/**
 * Brings products that are in Odoo already in line with the source: name and sales description of the product;
 * barcode and weight of the variant with the SKU; and the sales price of a product that has no other variants
 * (Odoo keeps one price on the product and adds each option's extra to it, so one variant's price cannot be set
 * on its own). Cost, stock, taxes and categories are never touched. The shared rules are in PlansProductUpdates.
 */
trait UpdatesOdooProducts
{
    use PlansProductUpdates;

    public function updateTerms(): array
    {
        return [
            'changes' => 'the name, sales description, sales price (for products without variants), barcode and weight',
            'kept' => 'Stock, cost, taxes and categories stay as they are.',
            'public' => false,
        ];
    }

    protected function platformName(): string
    {
        return 'Odoo';
    }

    protected function heldProducts(array $skus): array
    {
        $skus = array_values(array_unique(array_filter($skus, 'strlen')));
        $fields = array_merge(['default_code', 'lst_price', 'barcode', 'weight', 'product_tmpl_id'], $this->presentFields('product.product', ['weight_uom_name']));
        $rows = [];
        foreach (array_chunk($skus, 200) as $chunk) {
            array_push($rows, ...$this->client()->searchRead('product.product', [['default_code', 'in', $chunk]], $fields));
        }
        if ($rows === []) {
            return [];
        }

        $templateIds = array_values(array_unique(array_map(fn ($r) => (int) ($r['product_tmpl_id'][0] ?? 0), $rows)));
        $templates = [];
        foreach ($this->client()->searchRead('product.template', [['id', 'in', $templateIds]], ['name', 'description_sale', 'product_variant_count', 'type']) as $t) {
            $templates[(int) $t['id']] = $t;
        }
        // A bundle is read with its contents added to the description (see fetchProducts). Remember that text, so
        // that it coming back from another system is not written into Odoo as if it were new words.
        $kits = $this->kitComponents(array_keys($templates));
        $combos = $this->comboChoices(array_keys(array_filter($templates, fn ($t) => ($t['type'] ?? null) === 'combo')));

        $found = [];
        foreach ($rows as $r) {
            $id = (int) ($r['product_tmpl_id'][0] ?? 0);
            $template = $templates[$id] ?? null;
            if ($template === null) {
                continue;
            }
            $found[strtolower((string) $r['default_code'])][] = [
                'product_id' => (string) $id, 'variant_id' => (string) $r['id'],
                'options' => max(1, (int) ($template['product_variant_count'] ?? 1)), 'title' => (string) ($template['name'] ?? ''),
                'raw' => ['variant' => $r, 'template' => $template, 'as_read' => $this->bundleDescription($template, $kits[$id] ?? null, $combos[$id] ?? null)],
            ];
        }

        return $found;
    }

    /** What fetchProducts() would give as this bundle's description, or null when the product is not a bundle. */
    private function bundleDescription(array $template, ?array $kit, ?array $combo): ?string
    {
        $own = $this->text(trim((string) ($template['description_sale'] ?? '')));

        return match (true) {
            $kit !== null => $this->withContents($own, 'Includes', $this->describeComponents($kit, true)),
            ($template['type'] ?? null) === 'combo' => $this->withContents($own, 'Choose from', $this->describeComponents($combo ?? [], false)),
            default => null,
        };
    }

    protected function productChanges(array $record, array $held, string $title, array $mapping): array
    {
        $template = $held['raw']['template'];
        $input = $changes = [];

        if ($change = $this->nameChange($title, (string) $this->text($template['name'] ?? null))) {
            $input['name'] = trim($title);
            $changes[] = $change;
        }
        // The same text create() writes. Odoo sends false for an empty one.
        $description = (string) ($record['description'] ?? '');
        $asRead = $held['raw']['as_read'];
        $ownBundleText = $asRead !== null && $this->descriptionChange(nl2br(e($description)), nl2br(e($asRead))) === null;
        if (! $ownBundleText && ($change = $this->descriptionChange(nl2br(e($description)), (string) $this->text($template['description_sale'] ?? null)))) {
            $input['description_sale'] = $description;
            $changes[] = $change;
        }

        return [$input, $changes];
    }

    protected function variantChanges(array $record, array $held): array
    {
        $variant = $held['raw']['variant'];
        $input = $changes = [];
        $note = null;

        if ($change = $this->priceChange($record['price'] ?? null, $this->number($variant['lst_price'] ?? null))) {
            if ((int) $held['options'] === 1) {
                // Written on the product, where Odoo keeps it.
                $input['list_price'] = round((float) $record['price'], 2);
                $changes[] = $change;
            } else {
                $note = "The price was left as it is ({$change['from']}, not {$change['to']}): in Odoo the price belongs to the whole product, and each option adds its own extra.";
            }
        }
        $barcode = $this->text($variant['barcode'] ?? null);
        if ($change = $this->barcodeChange($record['barcode'] ?? null, $barcode)) {
            $input['barcode'] = trim((string) $record['barcode']);
            $changes[] = $change;
        }
        // Odoo may show weights in pounds.
        $unit = preg_match('/^lb/i', (string) ($this->text($variant['weight_uom_name'] ?? null) ?? '')) ? self::POUND_IN_KG : 1.0;
        if ($change = $this->weightChange($record['weight'] ?? null, (float) ($this->number($variant['weight'] ?? null) ?? 0) * $unit)) {
            $input['weight'] = round((float) $record['weight'] / $unit, 4);
            $changes[] = $change;
        }

        return [$input, $changes, $note];
    }

    public function update(array $decision): string
    {
        $apply = $decision['apply'];
        // The price lives on the product; the barcode and weight on the variant.
        $onProduct = $apply['product'] + array_intersect_key($apply['variant'], ['list_price' => true]);
        $onVariant = array_diff_key($apply['variant'], ['list_price' => true]);
        $changed = false;

        if ($onProduct !== []) {
            $this->client()->executeKw('product.template', 'write', [[(int) $apply['product_id']], $onProduct]);
            $changed = true;
        }
        if ($onVariant !== []) {
            try {
                $this->client()->executeKw('product.product', 'write', [[(int) $apply['variant_id']], $onVariant]);
            } catch (ConnectorException $e) {
                throw $changed
                    ? new ConnectorException('Only partly updated: the product details changed, but the barcode or weight did not. '.$e->getMessage())
                    : $e;
            }
        }

        return $apply['product_id'];
    }
}
