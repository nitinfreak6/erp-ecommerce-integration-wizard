<?php

namespace App\Connectors\Contracts;

use App\Connectors\ConnectionResult;

/**
 * The only contract the wizard knows about. One instance is built per
 * visitor session with that visitor's own credentials, so a connector holds
 * no global state.
 *
 * Entities: products | inventory | orders | fulfilment
 *
 * Canonical (platform-neutral) record shapes returned by fetch() and
 * accepted by create():
 *
 *   products   source_ref, sku, name, price, cost, barcode, weight, description, category
 *   inventory  source_ref, sku, name, location, quantity (and cost, per unit, with cost_currency if known, only when the source has one)
 *   orders     source_ref, reference, date, state, currency, total,
 *              customer{name,email}, lines[{sku,name,quantity,price}]
 *   fulfilment source_ref, order_reference, date, tracking, carrier, state
 *
 * Fields a platform does not have are null, never missing.
 */
interface Connector
{
    /**
     * Fields the visitor must fill in steps 4 / 5.
     *
     * @return list<array{key:string,label:string,type:string,help?:string,required?:bool,question?:string,placeholder?:string,group?:string}>
     *         type: text | url | password. question is the screen heading, placeholder the example in the box,
     *         and group puts alternative fields (such as a token instead of an ID and secret) behind a link.
     */
    public static function credentialFields(): array;

    /** Entities this connector can READ from (use as source). */
    public function readableEntities(): array;

    /** Entities this connector can WRITE to (use as target). */
    public function writableEntities(): array;

    /** Verify the credentials against the live system. Must not throw. */
    public function testConnection(): ConnectionResult;

    /** Total records available to read for an entity. */
    public function count(string $entity): int;

    /**
     * Read a page of canonical records.
     *
     * @return list<array<string,mixed>>
     */
    public function fetch(string $entity, int $limit, int $offset = 0): array;

    /**
     * Choices for the mapping step (step 6), keyed by group:
     * warehouses, price_lists, tax_codes, channels => [id => label].
     * Groups the platform lacks are returned empty.
     *
     * @return array<string,array<string,string>>
     */
    public function lookups(): array;

    /**
     * Mapping choices this platform actually applies when it is the TARGET, for
     * the entities being moved. Step 6 shows only these, so the visitor is never
     * asked to choose something that would be ignored.
     *
     * @param  list<string>  $entities
     * @return list<array{key:string,label:string,lookup:string,required:bool,help?:string}>
     *         lookup is a key of lookups(): warehouses | price_lists | tax_codes | channels
     */
    public function mappingFields(array $entities): array;

    /**
     * Decide, without writing anything, what create() would do with each record.
     * Used by the dry run and again by the real run, so both always agree.
     *
     * @param  list<array<string,mixed>>  $records  canonical records
     * @param  array<string,mixed>  $mapping
     * @return array<string,array{action:string,reason:?string,missing_product?:bool}>  source_ref => create | skip | fail.
     *         A failing stock line sets missing_product when the only problem is that its product does not exist
     *         yet, so the engine can accept it when the same transfer is creating that product.
     *
     * @throws \App\Connectors\ConnectorException when the whole batch cannot be planned
     */
    public function plan(string $entity, array $records, array $mapping = []): array;

    /**
     * Which of $keys already exist in this system, for duplicate skipping.
     * The match key depends on the entity (sku / order reference).
     *
     * @param  list<string>  $keys
     * @return list<string> the subset of $keys that exist
     */
    public function existingKeys(string $entity, array $keys): array;

    /**
     * Create one record (create-only: never updates). Returns the new id.
     *
     * @param  array<string,mixed>  $record   canonical record
     * @param  array<string,mixed>  $mapping  step 6 choices (warehouse, tax_code, ...)
     *
     * @throws \App\Connectors\ConnectorException
     */
    public function create(string $entity, array $record, array $mapping = []): string;
}
