<?php

namespace App\Services;

/**
 * Turns the technical reason a record was not created into something a visitor can act on.
 * The reasons are the connectors' own messages; anything unrecognised gets a safe general step.
 */
class FixList
{
    /** @return string a short instruction, written for someone who is not technical */
    public function suggest(string $message, string $source, string $target): string
    {
        $m = strtolower($message);

        return match (true) {
            str_contains($m, 'amounts are not converted') || str_contains($m, 'so this order was not added') => "Amounts are never converted, so there is nothing to correct in {$source}. Only orders in the same currency as your {$target} account (or that customer there) can be copied.",
            str_contains($m, 'woocommerce trash') || str_contains($m, 'lookup table') => "In {$target}, open Products, then Trash. Restore that product, or delete it permanently to free its SKU. Then run again.",
            str_contains($m, 'has no sku') || str_contains($m, 'no sku') => "Give it a SKU in {$source}, then run again. We match records by SKU, so one without a SKU cannot be checked.",
            str_contains($m, 'has no name') => "Give it a name in {$source}, then run again.",
            str_contains($m, 'no order number') => "Give the order a number or reference in {$source}, then run again.",
            str_contains($m, 'no lines') => "An order with nothing on it cannot be created. Add its items in {$source}, or leave it out.",
            str_contains($m, 'no quantity') => "Check the quantities on this order in {$source}. Each line needs a quantity above zero.",
            str_contains($m, 'whole-number') => "{$target} only accepts whole-number quantities. Round the quantity in {$source}, then run again.",
            str_contains($m, 'not linked to an order') => "Only shipments that belong to an order can be moved. Check the delivery's source document in {$source}.",
            str_contains($m, 'transfer orders first') => "Move the orders first: tick Orders as well, or create the order in {$target}. If that order is also in this list, sort it out first.",
            str_contains($m, 'nothing left to ship') => "Everything on this order is already shipped in {$target}, so there is nothing to do.",
            str_contains($m, 'transfer products first') || str_contains($m, 'no product with this sku') => "Move the products first: tick Products as well, or create this product in {$target}.",
            str_contains($m, 'not tracking') => "Turn on inventory tracking for this product in {$target}, then run again.",
            str_contains($m, 'negative') => "Stock cannot be negative. Correct the quantity in {$source}, then run again.",
            str_contains($m, 'variable products') => "Stock for products with variations is not supported yet. Set it directly in {$target}.",
            str_contains($m, 'duplicated sku') || str_contains($m, 'invalid or duplicated') => "{$target} already uses this SKU somewhere else (it may be a variation). Change the SKU in {$source}, then run again.",
            str_contains($m, 'not approved') => "{$target} has not approved this connection for order data yet. Check the approval in your {$target} app settings.",
            str_contains($m, 'unexpected') || str_contains($m, 'went wrong') => 'Something unexpected happened on our side. Run again in a few minutes. If it repeats, ask us for a hand.',
            str_contains($m, 'rejected') || str_contains($m, 'refused') || str_contains($m, ' said:') => "{$target} turned this record down. Read the message, correct the record in {$source}, then run again.",
            default => "Correct this record in {$source} and run again. Anything already moved is skipped. If you are stuck, ask us for a hand.",
        };
    }
}
