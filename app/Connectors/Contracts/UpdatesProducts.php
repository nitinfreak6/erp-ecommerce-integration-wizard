<?php

namespace App\Connectors\Contracts;

/**
 * A target that can bring products it already has in line with the source, when the visitor asks for that.
 * Nothing is deleted, and an empty value in the source never empties one in the target.
 */
interface UpdatesProducts
{
    /**
     * Looks again at the products the plan skips because their SKU exists. One that differs becomes
     * ['action' => 'update', 'reason' => note or null, 'changes' => [['label' => , 'from' => , 'to' => ], ...]]
     * with whatever update() needs; the others stay skipped, saying why.
     *
     * @param  list<array<string,mixed>>  $records
     * @param  array<string,array<string,mixed>>  $plan
     * @param  array<string,mixed>  $mapping
     * @return array<string,array<string,mixed>>
     */
    public function planUpdates(array $records, array $plan, array $mapping = []): array;

    /**
     * What the visitor is told before they ask for updates: what this target changes and what it leaves, and
     * whether its products are seen by shoppers (a change to one of those shows at once).
     *
     * @return array{changes:string,kept:string,public:bool}
     */
    public function updateTerms(): array;

    /**
     * Makes the changes of one 'update' decision.
     *
     * @param  array<string,mixed>  $decision
     * @return string the id of the product that was changed
     */
    public function update(array $decision): string;
}
