<?php

namespace App\Connectors\Contracts;

/**
 * A target that can create the variants of one product as a single product with options
 * (a WooCommerce variable product, a Shopify product with options). Targets without it get
 * every variant as its own product, which is always possible.
 *
 * A source record that is a variant carries 'group' => ['ref', 'title', 'size', 'options'];
 * see App\Connectors\Support\Variants::group().
 */
interface GroupsVariants
{
    /**
     * Null when these variants can go in as one product; otherwise a short reason why not,
     * after which they are created one by one.
     *
     * @param  list<array<string,mixed>>  $records  the variants of one product, already checked as new
     */
    public function groupingProblem(array $records): ?string;

    /**
     * Create the variants of ONE product together.
     *
     * @param  list<array<string,mixed>>  $records
     * @return array<string,string|\App\Connectors\ConnectorException> source_ref => the new id, or the error for that variant
     */
    public function createGroup(array $records, array $mapping = []): array;
}
