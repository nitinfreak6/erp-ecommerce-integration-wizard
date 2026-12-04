<?php

namespace App\Connectors\Shopify;

/** Shopify's standard product categories: searched by name, and set on new products the visitor matched. */
trait MatchesShopifyCategories
{
    public function mainCategories(): array
    {
        // Asked without a search or a parent, Shopify gives its top-level categories.
        return $this->categoryList($this->gql('query { taxonomy { categories(first: 50) { nodes { id fullName } } } }'));
    }

    public function searchCategories(string $words): array
    {
        return $this->categoryList($this->gql(
            'query ($words: String!) { taxonomy { categories(first: 20, search: $words) { nodes { id fullName } } } }',
            ['words' => $words],
        ));
    }

    /** @return list<array{id:string,name:string}> */
    private function categoryList(array $data): array
    {
        $nodes = $data['taxonomy']['categories']['nodes'] ?? [];

        return array_values(array_map(fn ($c) => ['id' => (string) $c['id'], 'name' => (string) $c['fullName']], $nodes));
    }

    public function categoryNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn ($id) => preg_match('#^gid://shopify/TaxonomyCategory/[a-z0-9-]+$#', (string) $id))));
        $names = [];
        foreach (array_chunk($ids, 50) as $chunk) {
            $nodes = $this->gql('query ($ids: [ID!]!) { nodes(ids: $ids) { ... on TaxonomyCategory { id fullName } } }', ['ids' => $chunk])['nodes'] ?? [];
            foreach ($nodes as $node) {
                if (isset($node['id'], $node['fullName'])) {
                    $names[(string) $node['id']] = (string) $node['fullName'];
                }
            }
        }

        return $names;
    }

    /**
     * What this record gets: the visitor's choice for its own category, else for the nearest one above it.
     * So a choice for a main category covers everything under it that has no choice of its own.
     *
     * @return array{id:string,name:string}|null
     */
    private function matchedCategory(array $record, array $mapping): ?array
    {
        foreach (array_reverse($record['category_match']['path'] ?? []) as $step) {
            if (isset($mapping['categories'][$step['key']])) {
                return $mapping['categories'][$step['key']];
            }
        }

        return null;
    }

    /**
     * Says in the dry run which category each new product will get.
     *
     * @param  list<array<string,mixed>>  $records
     * @param  array<string,array<string,mixed>>  $plan
     * @return array<string,array<string,mixed>>
     */
    private function announceCategories(array $records, array $plan, array $mapping): array
    {
        foreach ($records as $r) {
            $ref = (string) $r['source_ref'];
            if (($plan[$ref]['action'] ?? null) === 'create' && ($match = $this->matchedCategory($r, $mapping))) {
                $plan[$ref]['add_note'] = trim('Shopify category: '.$match['name'].'. '.($plan[$ref]['add_note'] ?? ''));
            }
        }

        return $plan;
    }
}
