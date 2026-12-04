<?php

namespace App\Connectors\Support;

/**
 * Shared dry-run logic for shipments (tracking). A shipment belongs to an order, and is moved by
 * marking that order as shipped in the target, so the order has to exist there. An order that is
 * already shipped is skipped, and so is a second shipment for the same order in one transfer.
 *
 * The using class provides findShippableOrders(): the orders it can find for these numbers, each with
 * whether it is already shipped.
 */
trait PlansShipments
{
    /**
     * @param  list<string>  $references  order numbers, in the original system's terms
     * @return array<string,array<string,mixed>> lower-case order number => ['shipped' => bool, ...target details]
     */
    abstract protected function findShippableOrders(array $references): array;

    /**
     * @param  list<array<string,mixed>>  $records
     * @return array<string,array{action:string,reason:?string,missing_order?:bool}>
     */
    protected function planShipments(array $records): array
    {
        $refs = array_values(array_filter(array_map(fn ($r) => trim((string) ($r['order_reference'] ?? '')), $records), 'strlen'));
        $found = $refs === [] ? [] : $this->findShippableOrders($refs);

        $plan = [];
        $seen = [];
        foreach ($records as $r) {
            $id = (string) $r['source_ref'];
            $order = trim((string) ($r['order_reference'] ?? ''));
            $info = $found[strtolower($order)] ?? null;

            $plan[$id] = match (true) {
                $order === '' => ['action' => 'fail', 'reason' => 'This shipment is not linked to an order.'],
                isset($seen[strtolower($order)]) => ['action' => 'skip', 'reason' => 'This order already has a shipment in this transfer.'],
                $info === null => ['action' => 'fail', 'reason' => "There is no order {$order} to mark as shipped. Transfer orders first.", 'missing_order' => true],
                (bool) ($info['shipped'] ?? false) => ['action' => 'skip', 'reason' => 'This order is already marked as shipped.'],
                default => ['action' => 'create', 'reason' => null],
            };

            if ($order !== '') {
                $seen[strtolower($order)] = true;
            }
        }

        return $plan;
    }

    /** Wording for the note or tracking line a target gets. */
    protected function shipmentText(array $shipment): string
    {
        $text = 'Shipped';
        if (filled($shipment['date'] ?? null)) {
            $text .= ' on '.\Illuminate\Support\Carbon::parse($shipment['date'])->utc()->format('Y-m-d');
        }
        if (filled($shipment['carrier'] ?? null)) {
            $text .= ' with '.$shipment['carrier'];
        }
        $text .= '.';
        if (filled($shipment['tracking'] ?? null)) {
            $text .= ' Tracking number: '.$shipment['tracking'].'.';
        }

        return $text.' Moved by Free Sync Wizard.';
    }
}
