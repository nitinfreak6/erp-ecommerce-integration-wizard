<?php

namespace Tests\Support;

use App\Connectors\ConnectionResult;
use App\Connectors\ConnectorException;
use App\Connectors\Contracts\Connector;
use App\Connectors\Contracts\GroupsVariants;
use App\Connectors\Support\PlansOrders;
use App\Connectors\Support\PlansProducts;
use App\Connectors\Support\PlansShipments;

/**
 * Stands in for a real platform. The connection works when the token is "good-token".
 * Tests program what it holds through the static properties, then call reset().
 */
class FakeConnector implements Connector, GroupsVariants
{
    use PlansOrders;
    use PlansProducts;
    use PlansShipments;

    /** @var list<array<string,mixed>> */
    public static array $seen = [];

    /** @var array<string,list<array<string,mixed>>> records this system holds, by entity */
    public static array $data = [];

    /** @var list<string> SKUs that already exist in the target */
    public static array $existing = [];

    /** @var list<array{entity:string,record:array<string,mixed>,mapping:array<string,mixed>}> */
    public static array $created = [];

    /** @var list<string> SKUs whose create() fails */
    public static array $failSkus = [];

    /** @var ?string when set, the target says it cannot group variants, and why */
    public static ?string $groupProblem = null;

    /** @var list<list<string>> the SKUs of each product created together */
    public static array $groupCreated = [];

    /** @var array<string,string> warehouse options the target offers */
    public static array $warehouses = ['w1' => 'Main', 'w2' => 'Spare'];

    public static function reset(): void
    {
        self::$seen = [];
        self::$data = [];
        self::$existing = [];
        self::$created = [];
        self::$failSkus = [];
        self::$groupProblem = null;
        self::$groupCreated = [];
        self::$shipped = [];
        self::$warehouses = ['w1' => 'Main', 'w2' => 'Spare'];
    }

    /** @return list<array<string,mixed>> */
    public static function products(int $n): array
    {
        return array_map(fn ($i) => ['source_ref' => (string) $i, 'sku' => "SKU-$i", 'name' => "Product $i", 'price' => 10.0 + $i], range(1, $n));
    }

    public function __construct(private readonly array $credentials, private readonly array $context = []) {}

    public static function credentialFields(): array
    {
        return [
            ['key' => 'host', 'label' => 'Host', 'type' => 'url', 'required' => true, 'question' => 'Where is your shop?', 'placeholder' => 'https://shop.example'],
            ['key' => 'token', 'label' => 'Token', 'type' => 'password', 'required' => true, 'help' => 'Find it in settings.'],
        ];
    }

    public function readableEntities(): array
    {
        return ['products', 'inventory', 'orders', 'fulfilment'];
    }

    public function writableEntities(): array
    {
        return ['products', 'inventory', 'orders', 'fulfilment'];
    }

    public function testConnection(): ConnectionResult
    {
        self::$seen[] = ['credentials' => $this->credentials, 'context' => $this->context];

        return ($this->credentials['token'] ?? null) === 'good-token'
            ? ConnectionResult::success('Connected.')
            : ConnectionResult::failure('The token was rejected.');
    }

    public function count(string $entity): int
    {
        return count(self::$data[$entity] ?? []);
    }

    public function fetch(string $entity, int $limit, int $offset = 0): array
    {
        return array_slice(self::$data[$entity] ?? [], $offset, $limit);
    }

    public function lookups(): array
    {
        return ['warehouses' => self::$warehouses, 'price_lists' => [], 'tax_codes' => [], 'channels' => []];
    }

    public function mappingFields(array $entities): array
    {
        return in_array('inventory', $entities, true)
            ? [['key' => 'warehouse', 'label' => 'Stock location', 'lookup' => 'warehouses', 'required' => true]]
            : [];
    }

    /** @var list<string> order numbers that already exist in the fake target, and the ones already shipped */
    public static array $shipped = [];

    protected function findShippableOrders(array $references): array
    {
        $found = [];
        foreach ($references as $ref) {
            if (in_array($ref, self::$existing, true)) {
                $found[strtolower($ref)] = ['shipped' => in_array($ref, self::$shipped, true)];
            }
        }

        return $found;
    }

    public function existingKeys(string $entity, array $keys): array
    {
        return array_values(array_intersect($keys, self::$existing));
    }

    public function plan(string $entity, array $records, array $mapping = []): array
    {
        if ($entity === 'products') {
            return $this->planProducts($records);
        }
        if ($entity === 'orders') {
            return $this->planOrders($records);
        }
        if ($entity === 'fulfilment') {
            return $this->planShipments($records);
        }

        // Stock needs its product to exist already, like the real Shopify target.
        $plan = [];
        foreach ($records as $r) {
            $plan[(string) $r['source_ref']] = in_array($r['sku'], self::$existing, true)
                ? ['action' => 'create', 'reason' => null]
                : ['action' => 'fail', 'reason' => 'No product with this SKU exists.', 'missing_product' => true];
        }

        return $plan;
    }

    public function groupingProblem(array $records): ?string
    {
        return self::$groupProblem;
    }

    public function createGroup(array $records, array $mapping = []): array
    {
        $out = [];
        $made = [];
        foreach ($records as $r) {
            if (in_array($r['sku'] ?? null, self::$failSkus, true)) {
                $out[(string) $r['source_ref']] = new ConnectorException('The platform refused this variant.');

                continue;
            }
            self::$existing[] = $r['sku'];
            $made[] = $r['sku'];
            $out[(string) $r['source_ref']] = 'grp-'.$r['sku'];
        }
        self::$groupCreated[] = $made;

        return $out;
    }

    public function create(string $entity, array $record, array $mapping = []): string
    {
        if (in_array($record['sku'] ?? null, self::$failSkus, true)) {
            throw new ConnectorException('The platform refused this record.');
        }
        self::$created[] = ['entity' => $entity, 'record' => $record, 'mapping' => $mapping];
        if ($entity === 'products') {
            self::$existing[] = $record['sku']; // now it exists, as a real platform would
        }

        return 'new-'.count(self::$created);
    }
}
