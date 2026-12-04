<?php

namespace App\Connectors\Support;

/**
 * Shared dry-run logic for products: a record is a duplicate when its SKU
 * already exists in the target (or appears earlier in the same batch), and it
 * cannot be created without a name and a SKU.
 *
 * The using class must provide existingKeys('products', $skus).
 */
trait PlansProducts
{
    /**
     * @param  list<array<string,mixed>>  $records
     * @return array<string,array{action:string,reason:?string}>
     */
    protected function planProducts(array $records): array
    {
        $skus = array_values(array_filter(array_map(fn ($r) => $r['sku'] ?? null, $records), 'strlen'));
        $existing = array_flip(array_map('strtolower', $this->existingKeys('products', $skus)));

        $plan = [];
        $seen = [];
        foreach ($records as $r) {
            $ref = (string) $r['source_ref'];
            $sku = trim((string) ($r['sku'] ?? ''));

            if (blank($r['name'] ?? null)) {
                $plan[$ref] = ['action' => 'fail', 'reason' => 'The product has no name.'];
            } elseif ($sku === '') {
                $plan[$ref] = ['action' => 'fail', 'reason' => filled($r['variant'] ?? null)
                    ? 'This variant has no SKU, so we cannot tell whether it already exists. Every variant needs its own SKU.'
                    : 'The product has no SKU, so we cannot tell whether it already exists.'];
            } elseif (isset($existing[strtolower($sku)])) {
                // "exists" lets a target that can update look at it again, when the visitor asked for that.
                $plan[$ref] = ['action' => 'skip', 'reason' => 'A product with this SKU already exists.', 'exists' => true];
            } elseif (isset($seen[strtolower($sku)])) {
                $plan[$ref] = ['action' => 'skip', 'reason' => 'The same SKU appears earlier in this transfer.'];
            } else {
                $plan[$ref] = ['action' => 'create', 'reason' => null];
                $seen[strtolower($sku)] = true;
            }
        }

        return $plan;
    }
}
