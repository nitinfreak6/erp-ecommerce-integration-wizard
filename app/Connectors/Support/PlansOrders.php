<?php

namespace App\Connectors\Support;

/**
 * Shared dry-run logic for orders. An order is a duplicate when its reference
 * already exists in the target (or appears earlier in the same batch), and it
 * cannot be created without a reference and at least one line with a quantity.
 *
 * The reference is the ORIGINAL system's order number. Importing an order tags it
 * with that number, and reading it back returns that number, so an order that
 * travels Odoo -> Shopify -> Odoo is recognised instead of being duplicated.
 *
 * The using class must provide existingKeys('orders', $references).
 */
trait PlansOrders
{
    /**
     * @param  list<array<string,mixed>>  $records
     * @param  bool  $wholeQuantities  refuse fractional quantities (the target cannot hold them)
     * @return array<string,array{action:string,reason:?string}>
     */
    protected function planOrders(array $records, bool $wholeQuantities = false): array
    {
        $refs = array_values(array_filter(array_map(fn ($r) => trim((string) ($r['reference'] ?? '')), $records), 'strlen'));
        $existing = array_flip(array_map('strtolower', $this->existingKeys('orders', $refs)));

        $plan = [];
        $seen = [];
        foreach ($records as $r) {
            $ref = (string) $r['source_ref'];
            $number = trim((string) ($r['reference'] ?? ''));
            $lines = (array) ($r['lines'] ?? []);

            if ($number === '') {
                $plan[$ref] = ['action' => 'fail', 'reason' => 'The order has no order number, so we cannot tell whether it already exists.'];
            } elseif ($lines === []) {
                $plan[$ref] = ['action' => 'fail', 'reason' => 'The order has no lines.'];
            } elseif (array_filter($lines, fn ($l) => ! is_numeric($l['quantity'] ?? null) || (float) $l['quantity'] <= 0) !== []) {
                $plan[$ref] = ['action' => 'fail', 'reason' => 'A line on this order has no quantity.'];
            } elseif ($wholeQuantities && array_filter($lines, fn ($l) => floor((float) $l['quantity']) != (float) $l['quantity']) !== []) {
                $plan[$ref] = ['action' => 'fail', 'reason' => 'This platform only accepts whole-number quantities.'];
            } elseif (isset($existing[strtolower($number)])) {
                $plan[$ref] = ['action' => 'skip', 'reason' => 'An order with this number already exists.'];
            } elseif (isset($seen[strtolower($number)])) {
                $plan[$ref] = ['action' => 'skip', 'reason' => 'The same order number appears earlier in this transfer.'];
            } else {
                $plan[$ref] = ['action' => 'create', 'reason' => null];
                $seen[strtolower($number)] = true;
            }
        }

        return $plan;
    }

    /**
     * For a target that takes an order's numbers as they are, in its own currency: an order in another currency
     * still goes in, so the dry run and the results say so on each one. The message is the same for every order
     * in that currency, so the pages group them.
     *
     * @param  list<array<string,mixed>>  $records
     * @param  array<string,array<string,mixed>>  $plan
     * @param  callable():string  $targetCurrency  only called when there is an order to compare with it
     * @param  string  $whose  for example "your Shopify store's"
     * @return array<string,array<string,mixed>>
     */
    protected function warnOtherCurrency(array $records, array $plan, callable $targetCurrency, string $whose): array
    {
        $theirs = null;
        foreach ($records as $r) {
            $ref = (string) $r['source_ref'];
            $currency = strtoupper(trim((string) ($r['currency'] ?? '')));
            if ($currency === '' || ($plan[$ref]['action'] ?? '') !== 'create') {
                continue;
            }
            $theirs ??= strtoupper(trim((string) $targetCurrency()));
            if ($theirs !== '' && $currency !== $theirs) {
                $plan[$ref]['reason'] = "Not converted: orders in {$currency} keep the same numbers but show as {$theirs}, {$whose} currency, so check their values. Each order's note keeps the original total.";
            }
        }

        return $plan;
    }

    /** The note added to every imported order, so a person can see where it came from. */
    protected function importNote(array $order): string
    {
        $note = 'Imported by Free Sync Wizard from order '.($order['reference'] ?? '?').'.';
        if (filled($order['currency'] ?? null) && is_numeric($order['total'] ?? null)) {
            $note .= sprintf(' Original total: %s %s.', $order['currency'], number_format((float) $order['total'], 2, '.', ''));
        }
        if (filled($order['date'] ?? null)) {
            $note .= ' Original date: '.\Illuminate\Support\Carbon::parse($order['date'])->utc()->format('Y-m-d H:i').' UTC.';
        }
        if (filled($order['customer']['name'] ?? null)) {
            $note .= ' Customer: '.$order['customer']['name'].'.';
        }

        return $note;
    }
}
