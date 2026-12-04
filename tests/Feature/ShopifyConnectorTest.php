<?php

namespace Tests\Feature;

use App\Connectors\ConnectorException;
use App\Connectors\Shopify\ShopifyConnector;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopifyConnectorTest extends TestCase
{
    private const LOC = 'gid://shopify/Location/1';

    /** @var list<array<string,mixed>> */
    private array $sent = [];

    private function connector(): ShopifyConnector
    {
        return new ShopifyConnector(['shop' => 'acme', 'access_token' => 'shpat_x'], ['role' => 'target', 'entities' => ['products', 'inventory']]);
    }

    /** Fake Shopify: each handler gets the GraphQL text and variables and returns the "data" payload. */
    private function fake(callable $handler): void
    {
        $this->sent = [];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (Request $request) use ($handler) {
            $body = $request->data();
            $this->sent[] = $body;

            return Http::response(['data' => $handler((string) ($body['query'] ?? ''), (array) ($body['variables'] ?? []))]);
        });
    }

    private function sentWith(string $needle): array
    {
        foreach ($this->sent as $body) {
            if (str_contains((string) ($body['query'] ?? ''), $needle)) {
                return $body;
            }
        }
        $this->fail("No request contained: $needle");
    }

    public function test_what_can_be_read_and_written(): void
    {
        $c = $this->connector();
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $c->readableEntities());
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $c->writableEntities());

        $this->expectException(ConnectorException::class);
        $c->count('customers');
    }

    public function test_products_are_read_per_variant_in_the_neutral_shape(): void
    {
        $this->fake(fn () => ['productVariants' => [
            'nodes' => [
                ['id' => 'gid://shopify/ProductVariant/11', 'sku' => 'A-1', 'barcode' => '123', 'price' => '19.90', 'title' => 'Default Title',
                    'inventoryItem' => ['unitCost' => ['amount' => '7.5'], 'measurement' => ['weight' => ['value' => 500, 'unit' => 'GRAMS']]],
                    'product' => ['title' => 'Mug', 'descriptionHtml' => '<p>Nice &amp; big</p>', 'productType' => 'Kitchen']],
                ['id' => 'gid://shopify/ProductVariant/12', 'sku' => '', 'barcode' => null, 'price' => '5.00', 'title' => 'Red',
                    'selectedOptions' => [['name' => 'Colour', 'value' => 'Red']],
                    'inventoryItem' => ['unitCost' => null, 'measurement' => ['weight' => null]],
                    'product' => ['id' => 'gid://shopify/Product/5', 'title' => 'Shirt', 'descriptionHtml' => '', 'productType' => '', 'variantsCount' => ['count' => 3]]],
            ],
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
        ]]);

        $rows = $this->connector()->fetch('products', 10);

        $this->assertSame(['source_ref' => '11', 'sku' => 'A-1', 'name' => 'Mug', 'price' => 19.9, 'cost' => 7.5, 'barcode' => '123',
            'weight' => 0.5, 'description' => 'Nice & big', 'category' => 'Kitchen'], $rows[0]);
        $this->assertSame('Shirt - Red', $rows[1]['name']);
        $this->assertNull($rows[1]['sku'], 'an empty SKU is null, never an empty string');
        $this->assertNull($rows[1]['weight']);

        $this->assertSame('Red', $rows[1]['variant']);
        $this->assertSame(\App\Connectors\Support\Variants::NOTE, $rows[1]['note']);
        $this->assertArrayNotHasKey('variant', $rows[0], '"Default Title" means the product has no variants');
        $this->assertArrayNotHasKey('group', $rows[0]);
        $this->assertSame(['ref' => 'shopify:5', 'title' => 'Shirt', 'size' => 3, 'options' => ['Colour' => 'Red']], $rows[1]['group']);
    }

    public function test_product_plan_skips_existing_skus_and_flags_missing_ones(): void
    {
        $this->fake(fn () => ['productVariants' => ['nodes' => [['sku' => 'EXISTS', 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/1', 'tracked' => true]]]]]);

        $plan = $this->connector()->plan('products', [
            ['source_ref' => '1', 'sku' => 'exists', 'name' => 'A'],
            ['source_ref' => '2', 'sku' => 'NEW', 'name' => 'B'],
            ['source_ref' => '3', 'sku' => '', 'name' => 'C'],
            ['source_ref' => '4', 'sku' => 'NEW', 'name' => 'D'],
        ]);

        $this->assertSame(['skip', 'create', 'fail', 'skip'], array_column($plan, 'action'));
        $this->assertStringContainsString('no SKU', $plan['3']['reason']);
        $this->assertStringContainsString('earlier in this transfer', $plan['4']['reason']);
    }

    public function test_search_only_trusts_an_exact_sku_and_escapes_quotes(): void
    {
        // Shopify's search is fuzzy: it returns a near match, which must not count.
        $this->fake(fn () => ['productVariants' => ['nodes' => [['sku' => 'AC-0011', 'inventoryItem' => ['id' => 'x', 'tracked' => true]]]]]);

        $found = $this->connector()->existingKeys('products', ['AC-001', 'say "hi"']);

        $this->assertSame([], $found);
        $this->assertStringContainsString('sku:\\"AC-001\\"', json_encode($this->sentWith('productVariants')['variables']['q']) ?: '');
        $this->assertStringContainsString('say \\"hi\\"', $this->sentWith('productVariants')['variables']['q']);
    }

    public function test_a_new_product_is_created_as_a_draft_with_its_details(): void
    {
        $this->fake(fn () => ['productSet' => ['product' => ['id' => 'gid://shopify/Product/99'], 'userErrors' => []]]);

        $id = $this->connector()->create('products', [
            'name' => 'Mug', 'sku' => 'A-1', 'price' => 19.9, 'cost' => 7.5, 'barcode' => '123', 'weight' => 0.5,
            'description' => "Line 1\n<b>x</b>", 'category' => 'Kitchen',
        ]);

        $this->assertSame('99', $id);
        $input = $this->sentWith('productSet')['variables']['input'];
        $this->assertSame('DRAFT', $input['status'], 'a free test never publishes to a storefront');
        $this->assertSame('Mug', $input['title']);
        $this->assertSame('Kitchen', $input['productType']);
        $this->assertSame("Line 1<br />\n&lt;b&gt;x&lt;/b&gt;", $input['descriptionHtml'], 'description text is escaped, not injected as HTML');
        $variant = $input['variants'][0];
        $this->assertSame(['A-1', '123', '19.90'], [$variant['sku'], $variant['barcode'], $variant['price']]);
        $this->assertTrue($variant['inventoryItem']['tracked']);
        $this->assertSame('7.50', $variant['inventoryItem']['cost']);
        $this->assertSame(['value' => 0.5, 'unit' => 'KILOGRAMS'], $variant['inventoryItem']['measurement']['weight']);
    }

    private function variant(string $ref, ?string $sku, array $options, float $price = 40.0): array
    {
        return ['source_ref' => $ref, 'sku' => $sku, 'name' => 'Hoodie', 'price' => $price, 'description' => 'Warm.', 'category' => 'Clothes',
            'group' => \App\Connectors\Support\Variants::group('x:1', 'Hoodie', 3, $options)];
    }

    public function test_the_variants_of_a_product_become_one_draft_product_with_options(): void
    {
        $this->fake(fn () => ['productSet' => ['product' => ['id' => 'gid://shopify/Product/7', 'variants' => ['nodes' => [
            ['id' => 'gid://shopify/ProductVariant/71', 'sku' => 'H-S', 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/1', 'tracked' => true]],
            ['id' => 'gid://shopify/ProductVariant/72', 'sku' => 'h-m', 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/2', 'tracked' => true]],
        ]]], 'userErrors' => []]]);

        $out = $this->connector()->createGroup([
            $this->variant('a', 'H-S', ['Size' => 'S', 'Colour' => 'Red']),
            $this->variant('b', 'H-M', ['Size' => 'M', 'Colour' => 'Red'], 42.0),
            $this->variant('c', 'H-L', ['Size' => 'L', 'Colour' => 'Red']),
        ]);

        $input = $this->sentWith('productSet')['variables']['input'];
        $this->assertSame(['Hoodie', 'DRAFT', 'Clothes'], [$input['title'], $input['status'], $input['productType']]);
        $this->assertSame([
            ['name' => 'Size', 'values' => [['name' => 'S'], ['name' => 'M'], ['name' => 'L']]],
            ['name' => 'Colour', 'values' => [['name' => 'Red']]],
        ], $input['productOptions']);
        $this->assertCount(3, $input['variants']);
        $this->assertSame([['optionName' => 'Size', 'name' => 'M'], ['optionName' => 'Colour', 'name' => 'Red']], $input['variants'][1]['optionValues']);
        $this->assertSame(['H-S', 'H-M', 'H-L'], array_column($input['variants'], 'sku'));
        $this->assertSame(['40.00', '42.00', '40.00'], array_column($input['variants'], 'price'));
        $this->assertTrue($input['variants'][0]['inventoryItem']['tracked']);

        $this->assertSame('71', $out['a']);
        $this->assertSame('72', $out['b'], 'SKUs match whatever their case');
        $this->assertInstanceOf(ConnectorException::class, $out['c'], 'a variant Shopify did not return is not reported as created');
    }

    public function test_a_refused_group_throws_with_shopifys_message(): void
    {
        $this->fake(fn () => ['productSet' => ['product' => null, 'userErrors' => [['field' => ['variants'], 'message' => 'Too many variants']]]]);

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessage('Shopify said: Too many variants');
        $this->connector()->createGroup([$this->variant('a', 'H-S', ['Size' => 'S']), $this->variant('b', 'H-M', ['Size' => 'M'])]);
    }

    public function test_variants_that_cannot_share_a_shopify_product_say_why(): void
    {
        $c = $this->connector();

        $this->assertNull($c->groupingProblem([$this->variant('a', 'A', ['Size' => 'S']), $this->variant('b', 'B', ['Size' => 'M'])]));
        $this->assertStringContainsString('same options', $c->groupingProblem([$this->variant('a', 'A', ['Size' => 'S']), $this->variant('b', 'B', ['Colour' => 'Red'])]));
        $this->assertStringContainsString('same option values', $c->groupingProblem([$this->variant('a', 'A', ['Size' => 'S']), $this->variant('b', 'B', ['Size' => 'S'])]));

        $four = ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'];
        $this->assertStringContainsString('at most 3 options', $c->groupingProblem([$this->variant('a', 'A', $four), $this->variant('b', 'B', [...$four, 'A' => '9'])]));

        $many = array_map(fn ($i) => $this->variant("v{$i}", "S{$i}", ['Size' => "n{$i}"]), range(1, 251));
        $this->assertStringContainsString('more than 250 variants', $c->groupingProblem($many));
    }

    public function test_stock_for_a_variant_created_a_moment_ago_needs_no_search(): void
    {
        $this->fake(fn (string $q) => match (true) {
            str_contains($q, 'productSet') => ['productSet' => ['product' => ['id' => 'gid://shopify/Product/7', 'variants' => ['nodes' => [
                ['id' => 'gid://shopify/ProductVariant/71', 'sku' => 'H-S', 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/1', 'tracked' => true]],
            ]]], 'userErrors' => []]],
            str_contains($q, 'inventoryActivate') => ['inventoryActivate' => ['inventoryLevel' => ['id' => 'x'], 'userErrors' => []]],
            str_contains($q, 'inventorySetQuantities') => ['inventorySetQuantities' => ['inventoryAdjustmentGroup' => ['id' => 'y'], 'userErrors' => []]],
            default => [],
        });

        $c = $this->connector();
        $c->createGroup([$this->variant('a', 'H-S', ['Size' => 'S']), $this->variant('b', 'H-M', ['Size' => 'M'])]);
        $c->create('inventory', ['sku' => 'H-S', 'quantity' => 4], ['warehouse' => self::LOC]);

        $searches = array_filter($this->sent, fn ($b) => str_contains((string) ($b['query'] ?? ''), 'productVariants(first: 250, query'));
        $this->assertCount(0, $searches, 'the new variant is already known, so there is no search by SKU');
        $this->assertSame('gid://shopify/InventoryItem/1', $this->sentWith('inventoryActivate')['variables']['item']);
    }

    public function test_stock_carries_the_unit_cost_and_its_currency_only_when_the_shop_has_one(): void
    {
        $node = fn (int $id, ?array $cost) => ['id' => "gid://shopify/ProductVariant/$id", 'sku' => "S-$id", 'title' => 'Default Title', 'inventoryQuantity' => 3,
            'inventoryItem' => ['tracked' => true, 'unitCost' => $cost], 'product' => ['title' => 'Mug']];
        $this->fake(fn () => ['productVariants' => [
            'nodes' => [$node(1, ['amount' => '40.50', 'currencyCode' => 'USD']), $node(2, null), $node(3, ['amount' => '0.0', 'currencyCode' => 'USD'])],
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
        ]]);

        $rows = $this->connector()->fetch('inventory', 10);

        $this->assertSame([40.5, 'USD'], [$rows[0]['cost'], $rows[0]['cost_currency']]);
        $this->assertArrayNotHasKey('cost', $rows[1]);
        $this->assertArrayNotHasKey('cost', $rows[2]);
        $this->assertStringContainsString('unitCost { amount currencyCode }', $this->sent[0]['query']);
    }

    public function test_stock_is_read_per_tracked_variant(): void
    {
        $this->fake(fn () => ['productVariants' => [
            'nodes' => [
                ['id' => 'gid://shopify/ProductVariant/11', 'sku' => 'A-1', 'title' => 'Default Title', 'inventoryQuantity' => 12, 'inventoryItem' => ['tracked' => true], 'product' => ['title' => 'Mug']],
                ['id' => 'gid://shopify/ProductVariant/12', 'sku' => 'B-1', 'title' => 'Red', 'inventoryQuantity' => 0, 'inventoryItem' => ['tracked' => false], 'product' => ['title' => 'Shirt']],
                ['id' => 'gid://shopify/ProductVariant/13', 'sku' => '', 'title' => 'Blue', 'inventoryQuantity' => 5, 'inventoryItem' => ['tracked' => true], 'product' => ['title' => 'Shirt']],
            ],
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
        ]]);

        $rows = $this->connector()->fetch('inventory', 10);

        $this->assertCount(2, $rows, 'a variant Shopify does not track has no count to move');
        $this->assertSame(['source_ref' => '11', 'sku' => 'A-1', 'name' => 'Mug', 'location' => 'Shopify', 'quantity' => 12.0], $rows[0]);
        $this->assertNull($rows[1]['sku'], 'an empty SKU is null');
        $this->assertSame('Shirt - Blue', $rows[1]['name']);
    }

    public function test_shipments_are_fulfilments_with_their_tracking(): void
    {
        $this->fake(fn (string $q) => str_contains($q, 'ordersCount')
            ? ['ordersCount' => ['count' => 3]]
            : ['orders' => [
                'nodes' => [
                    ['id' => 'gid://shopify/Order/1', 'name' => '#1001', 'tags' => [], 'fulfillments' => [
                        ['id' => 'gid://shopify/Fulfillment/91', 'createdAt' => '2026-11-20T10:00:00Z', 'status' => 'SUCCESS', 'trackingInfo' => [['number' => '1Z999', 'company' => 'UPS']]],
                        ['id' => 'gid://shopify/Fulfillment/92', 'createdAt' => '2026-11-20T11:00:00Z', 'status' => 'CANCELLED', 'trackingInfo' => []],
                    ]],
                    ['id' => 'gid://shopify/Order/2', 'name' => '#1002', 'tags' => ['sync-wizard', 'sw:S00007'], 'fulfillments' => [
                        ['id' => 'gid://shopify/Fulfillment/93', 'createdAt' => '2026-11-21T08:00:00Z', 'status' => 'SUCCESS', 'trackingInfo' => []],
                    ]],
                ],
                'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
            ]]);

        $c = $this->connector();
        $this->assertSame(3, $c->count('fulfilment'));
        $this->assertStringContainsString('fulfillment_status:shipped', $this->sentWith('ordersCount')['query']);

        $rows = $c->fetch('fulfilment', 10);

        $this->assertCount(2, $rows, 'a cancelled fulfilment is not a shipment');
        $this->assertSame(['source_ref' => '91', 'order_reference' => '#1001', 'date' => '2026-11-20T10:00:00Z', 'tracking' => '1Z999', 'carrier' => 'UPS', 'state' => 'success'], $rows[0]);
        $this->assertSame('S00007', $rows[1]['order_reference'], 'an imported order is known by the number it arrived with');
        $this->assertNull($rows[1]['tracking']);
    }

    public function test_shopify_refusals_become_readable_errors(): void
    {
        $this->fake(fn () => ['productSet' => ['product' => null, 'userErrors' => [['field' => ['title'], 'message' => 'Title is too long']]]]);

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessage('Shopify said: Title is too long');
        $this->connector()->create('products', ['name' => 'X', 'sku' => 'S']);
    }

    private function stockLookup(?int $available, bool $tracked = true): callable
    {
        return fn (string $q) => str_contains($q, 'productVariants')
            ? ['productVariants' => ['nodes' => [['sku' => 'A-1', 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/5', 'tracked' => $tracked,
                'inventoryLevel' => $available === null ? null : ['quantities' => [['name' => 'available', 'quantity' => $available]]]]]]]]
            : [];
    }

    public function test_stock_plan_decides_create_skip_or_fail_per_line(): void
    {
        $lines = fn (float $qty, string $sku = 'A-1') => [['source_ref' => '1', 'sku' => $sku, 'name' => 'Mug', 'quantity' => $qty]];

        $this->fake($this->stockLookup(null));
        $this->assertSame('create', $this->connector()->plan('inventory', $lines(5), ['warehouse' => self::LOC])['1']['action']);

        $this->fake($this->stockLookup(12));
        $plan = $this->connector()->plan('inventory', $lines(5), ['warehouse' => self::LOC]);
        $this->assertSame('skip', $plan['1']['action']);
        $this->assertStringContainsString('Already has 12', $plan['1']['reason']);

        $this->fake($this->stockLookup(null, tracked: false));
        $this->assertStringContainsString('not tracking', $this->connector()->plan('inventory', $lines(5), ['warehouse' => self::LOC])['1']['reason']);

        $this->fake($this->stockLookup(null));
        $this->assertSame('fail', $this->connector()->plan('inventory', $lines(-1), ['warehouse' => self::LOC])['1']['action']);

        $missing = $this->connector()->plan('inventory', $lines(5, 'OTHER'), ['warehouse' => self::LOC])['1'];
        $this->assertSame('fail', $missing['action']);
        $this->assertTrue($missing['missing_product'], 'lets the engine accept it when this transfer creates the product');
    }

    public function test_stock_plan_needs_a_location(): void
    {
        $this->fake(fn () => []);

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessage('Choose which Shopify location');
        $this->connector()->plan('inventory', [['source_ref' => '1', 'sku' => 'A-1', 'quantity' => 1]], []);
    }

    public function test_stock_is_set_with_idempotency_keys_and_a_safety_check(): void
    {
        $this->fake(function (string $q) {
            return match (true) {
                str_contains($q, 'productVariants') => ['productVariants' => ['nodes' => [['sku' => 'A-1', 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/5', 'tracked' => true, 'inventoryLevel' => null]]]]],
                str_contains($q, 'inventoryActivate') => ['inventoryActivate' => ['inventoryLevel' => ['id' => 'l'], 'userErrors' => []]],
                default => ['inventorySetQuantities' => ['inventoryAdjustmentGroup' => ['id' => 'gid://shopify/InventoryAdjustmentGroup/77'], 'userErrors' => []]],
            };
        });

        $c = $this->connector();
        $c->plan('inventory', [['source_ref' => '1', 'sku' => 'A-1', 'quantity' => 12.6]], ['warehouse' => self::LOC]);
        $id = $c->create('inventory', ['sku' => 'A-1', 'quantity' => 12.6], ['warehouse' => self::LOC]);

        $this->assertSame('77', $id);
        $activate = $this->sentWith('inventoryActivate');
        $set = $this->sentWith('inventorySetQuantities');
        $this->assertStringContainsString('@idempotent(key: $key)', $activate['query']);
        $this->assertStringContainsString('@idempotent(key: $key)', $set['query']);
        $this->assertNotSame($activate['variables']['key'], $set['variables']['key']);

        $q = $set['variables']['input']['quantities'][0];
        $this->assertSame(13, $q['quantity']);
        $this->assertSame(0, $q['changeFromQuantity'], 'a change made by someone else in between is refused, not overwritten');
        $this->assertSame(self::LOC, $q['locationId']);
        $this->assertSame('available', $set['variables']['input']['name']);
    }

    public function test_locations_become_the_warehouse_choices(): void
    {
        $this->fake(fn () => ['locations' => ['nodes' => [
            ['id' => self::LOC, 'name' => 'Shop', 'isActive' => true],
            ['id' => 'gid://shopify/Location/2', 'name' => 'Old', 'isActive' => false],
        ]]]);

        $lookups = $this->connector()->lookups();

        $this->assertSame([self::LOC => 'Shop'], $lookups['warehouses']);
        $this->assertSame([], $lookups['tax_codes']);

        $this->assertSame('warehouse', $this->connector()->mappingFields(['products', 'inventory'])[0]['key']);
        $this->assertSame([], $this->connector()->mappingFields(['products']));
    }


    private function orderNode(array $over = []): array
    {
        return $over + [
            'id' => 'gid://shopify/Order/501', 'name' => '#1001', 'createdAt' => '2026-11-10T09:00:00Z', 'tags' => [],
            'currencyCode' => 'USD', 'displayFinancialStatus' => 'PAID', 'currentTotalPriceSet' => ['shopMoney' => ['amount' => '120.50']],
            'email' => 'sam@acme.test', 'customer' => ['displayName' => 'Sam Lee', 'email' => 'sam@acme.test'],
            'lineItems' => ['nodes' => [
                ['sku' => 'A-1', 'name' => 'Mug', 'quantity' => 2, 'originalUnitPriceSet' => ['shopMoney' => ['amount' => '10.25']]],
                ['sku' => null, 'name' => 'Gift', 'quantity' => 1, 'originalUnitPriceSet' => ['shopMoney' => ['amount' => '100.00']]],
            ]],
        ];
    }

    public function test_orders_are_read_in_the_neutral_shape_and_an_imported_order_keeps_its_original_number(): void
    {
        $this->fake(fn () => ['orders' => ['nodes' => [
            $this->orderNode(),
            $this->orderNode(['id' => 'gid://shopify/Order/502', 'name' => '#1002', 'tags' => ['sync-wizard', 'sw:S00007']]),
        ], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]);

        $rows = $this->connector()->fetch('orders', 10);

        $this->assertSame([
            'source_ref' => '501', 'reference' => '#1001', 'date' => '2026-11-10T09:00:00Z', 'state' => 'PAID', 'currency' => 'USD', 'total' => 120.5,
            'customer' => ['name' => 'Sam Lee', 'email' => 'sam@acme.test'],
            'lines' => [
                ['sku' => 'A-1', 'name' => 'Mug', 'quantity' => 2.0, 'price' => 10.25],
                ['sku' => null, 'name' => 'Gift', 'quantity' => 1.0, 'price' => 100.0],
            ],
        ], $rows[0]);
        $this->assertSame('S00007', $rows[1]['reference'], 'the number the order had where it came from, so it is not imported twice');
    }

    public function test_orders_still_come_without_customer_details_when_shopify_withholds_them(): void
    {
        $calls = 0;
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (Request $request) use (&$calls) {
            $calls++;
            $query = (string) ($request->data()['query'] ?? '');
            if (str_contains($query, 'customer {')) {
                return Http::response(['errors' => [['message' => 'This app is not approved to access the Customer object.']]]);
            }
            $node = $this->orderNode();
            unset($node['email'], $node['customer']);

            return Http::response(['data' => ['orders' => ['nodes' => [$node], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]]);
        });

        $rows = $this->connector()->fetch('orders', 5);

        $this->assertCount(1, $rows);
        $this->assertSame(['name' => null, 'email' => null], $rows[0]['customer']);
        $this->assertSame(2, $calls, 'one denied attempt, then one without the customer fields');
    }

    public function test_an_app_not_approved_for_order_data_is_told_so_at_connection_time(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'shop.json')) {
                return Http::response(['shop' => ['name' => 'Acme']]);
            }
            if (str_contains($url, 'access_scopes')) {
                return Http::response(['access_scopes' => [['handle' => 'read_orders']]]);
            }

            return Http::response(['errors' => [['message' => 'This app is not approved to access the Order object. See https://shopify.dev/x']]]);
        });

        $result = (new ShopifyConnector(['shop' => 'acme', 'access_token' => 't'], ['role' => 'source', 'entities' => ['orders']]))->testConnection();

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('Protected customer data access', $result->message);
        $this->assertStringNotContainsString('shopify.dev', $result->message);
    }

    public function test_an_order_is_created_quietly_in_the_shops_currency_and_tagged_with_its_number(): void
    {
        $this->fake(fn (string $q) => match (true) {
            str_contains($q, 'currencyCode } }') => ['shop' => ['currencyCode' => 'USD']],
            default => ['orderCreate' => ['order' => ['id' => 'gid://shopify/Order/900'], 'userErrors' => []]],
        });

        $id = $this->connector()->create('orders', [
            'reference' => 'S00001', 'date' => '2026-11-18 09:30:00', 'currency' => 'INR', 'total' => 115000,
            'customer' => ['name' => 'Test Buyer', 'email' => 'test.buyer@example.test'],
            'lines' => [['sku' => 'AC-001', 'name' => 'Air conditioner', 'quantity' => 1, 'price' => 45000], ['sku' => null, 'name' => 'Gift wrap', 'quantity' => 2.0, 'price' => 0]],
        ]);

        $this->assertSame('900', $id);
        $call = $this->sentWith('orderCreate')['variables'];
        $this->assertSame(['inventoryBehaviour' => 'BYPASS', 'sendReceipt' => false, 'sendFulfillmentReceipt' => false], $call['options'], 'no customer email, no stock movement');
        $order = $call['order'];
        $this->assertSame(['sync-wizard', 'sw:S00001'], $order['tags']);
        $this->assertSame('2026-11-18T09:30:00Z', $order['processedAt']);
        $this->assertSame('test.buyer@example.test', $order['email']);
        $this->assertStringContainsString('Original total: INR 115000.00', $order['note']);
        $this->assertSame('USD', $order['lineItems'][0]['priceSet']['shopMoney']['currencyCode'], 'amounts go in the shop currency; the original is in the note');
        $this->assertSame('45000.00', $order['lineItems'][0]['priceSet']['shopMoney']['amount']);
        $this->assertSame(2, $order['lineItems'][1]['quantity']);
        $this->assertArrayNotHasKey('sku', $order['lineItems'][1], 'a line without a SKU sends none');
    }

    public function test_an_order_in_another_currency_still_goes_in_and_says_its_numbers_are_not_converted(): void
    {
        $this->fake(fn (string $q) => str_contains($q, 'currencyCode } }')
            ? ['shop' => ['currencyCode' => 'USD']]
            : ['orders' => ['nodes' => [['name' => '#1003', 'tags' => ['sw:OLD']]]]]);

        $order = fn (string $ref, string $number, ?string $currency) => ['source_ref' => $ref, 'reference' => $number, 'currency' => $currency,
            'lines' => [['sku' => 'A', 'name' => 'Mug', 'quantity' => 1, 'price' => 99]]];
        $plan = $this->connector()->plan('orders', [
            $order('1', 'A1', 'INR'), $order('2', 'A2', 'inr'), $order('3', 'A3', 'USD'), $order('4', 'A4', null), $order('5', 'OLD', 'INR'),
        ]);

        $this->assertSame(['create', 'create', 'create', 'create', 'skip'], array_column($plan, 'action'), 'a warning, not a refusal');
        $this->assertStringStartsWith('Not converted: orders in INR keep the same numbers but show as USD', $plan['1']['reason']);
        $this->assertSame($plan['1']['reason'], $plan['2']['reason'], 'one message per currency, so the pages group them');
        $this->assertNull($plan['3']['reason'], 'same currency as the shop');
        $this->assertNull($plan['4']['reason'], 'currency not known');
        $this->assertStringNotContainsString('Not converted', $plan['5']['reason'], 'nothing is added, so nothing to warn about');
        $this->assertCount(1, array_filter($this->sent, fn ($s) => str_contains($s['query'], 'currencyCode } }')), 'the shop is asked once');
    }

    public function test_the_shop_currency_is_not_asked_for_when_no_order_names_one(): void
    {
        $this->fake(fn () => ['orders' => ['nodes' => []]]);

        $this->connector()->plan('orders', [['source_ref' => '1', 'reference' => 'A1', 'lines' => [['sku' => 'A', 'quantity' => 1, 'price' => 5]]]]);

        $this->assertCount(0, array_filter($this->sent, fn ($s) => str_contains($s['query'], 'currencyCode } }')));
    }

    public function test_imported_orders_are_found_by_their_tag_and_planned_accordingly(): void
    {
        $this->fake(fn () => ['orders' => ['nodes' => [['name' => '#1003', 'tags' => ['sync-wizard', 'sw:S00001']]]]]);

        $line = [['sku' => 'A', 'name' => 'Mug', 'quantity' => 1, 'price' => 5]];
        $plan = $this->connector()->plan('orders', [
            ['source_ref' => '1', 'reference' => 'S00001', 'lines' => $line],
            ['source_ref' => '2', 'reference' => 'S00002', 'lines' => $line],
            ['source_ref' => '3', 'reference' => '', 'lines' => $line],
            ['source_ref' => '4', 'reference' => 'S00004', 'lines' => []],
            ['source_ref' => '5', 'reference' => 'S00005', 'lines' => [['sku' => 'A', 'name' => 'Mug', 'quantity' => 1.5, 'price' => 5]]],
            ['source_ref' => '6', 'reference' => 'S00002', 'lines' => $line],
        ]);

        $this->assertSame(['skip', 'create', 'fail', 'fail', 'fail', 'skip'], array_column($plan, 'action'));
        $this->assertStringContainsString('whole-number', $plan['5']['reason']);
        $this->assertStringContainsString('earlier in this transfer', $plan['6']['reason']);
        $this->assertStringContainsString('sw:S00001', $this->sentWith('orders(first: 250')['variables']['q']);
    }


    private function shipOrder(string $name, array $tags, array $statuses): array
    {
        return ['id' => 'gid://shopify/Order/'.rand(10, 99), 'name' => $name, 'tags' => $tags,
            'fulfillmentOrders' => ['nodes' => array_map(fn ($st, $i) => ['id' => "gid://shopify/FulfillmentOrder/$i", 'status' => $st], $statuses, array_keys($statuses))]];
    }

    public function test_shipments_need_the_order_to_exist_and_skip_orders_already_shipped(): void
    {
        $this->fake(fn () => ['orders' => ['nodes' => [
            $this->shipOrder('#1001', ['sync-wizard', 'sw:S00001'], ['OPEN']),
            $this->shipOrder('#1002', [], ['CLOSED']),
        ]]]);

        $plan = $this->connector()->plan('fulfilment', [
            ['source_ref' => '1', 'order_reference' => 'S00001', 'tracking' => 'T1'],       // found by its tag, waiting to ship
            ['source_ref' => '2', 'order_reference' => '#1002'],                             // found by the shop's number, already shipped
            ['source_ref' => '3', 'order_reference' => 'NOPE'],                              // not in the shop
            ['source_ref' => '4', 'order_reference' => ''],                                  // not linked to an order
            ['source_ref' => '5', 'order_reference' => 'S00001'],                            // second shipment for the same order
        ]);

        $this->assertSame(['create', 'skip', 'fail', 'fail', 'skip'], array_column($plan, 'action'));
        $this->assertStringContainsString('already marked as shipped', $plan['2']['reason']);
        $this->assertTrue($plan['3']['missing_order'], 'lets the engine accept it when this transfer creates the order');
        $this->assertStringContainsString('Transfer orders first', $plan['3']['reason']);
        $this->assertStringContainsString('not linked to an order', $plan['4']['reason']);
    }

    public function test_a_shipment_marks_the_open_fulfilment_orders_shipped_with_tracking_and_no_customer_email(): void
    {
        $this->fake(fn (string $q) => str_contains($q, 'fulfillmentCreate')
            ? ['fulfillmentCreate' => ['fulfillment' => ['id' => 'gid://shopify/Fulfillment/88'], 'userErrors' => []]]
            : ['orders' => ['nodes' => [$this->shipOrder('#1001', ['sw:S00001'], ['OPEN', 'CLOSED', 'IN_PROGRESS'])]]]);

        $c = $this->connector();
        $c->plan('fulfilment', [['source_ref' => '1', 'order_reference' => 'S00001']]);
        $id = $c->create('fulfilment', ['order_reference' => 'S00001', 'tracking' => 'JD0146', 'carrier' => 'DHL']);

        $this->assertSame('88', $id);
        $input = $this->sentWith('fulfillmentCreate')['variables']['fulfillment'];
        $this->assertFalse($input['notifyCustomer']);
        $this->assertSame(['number' => 'JD0146', 'company' => 'DHL'], $input['trackingInfo']);
        $this->assertSame([['fulfillmentOrderId' => 'gid://shopify/FulfillmentOrder/0'], ['fulfillmentOrderId' => 'gid://shopify/FulfillmentOrder/2']],
            $input['lineItemsByFulfillmentOrder'], 'only the ones still waiting');
    }

    public function test_a_shipment_without_a_tracking_number_sends_none(): void
    {
        $this->fake(fn (string $q) => str_contains($q, 'fulfillmentCreate')
            ? ['fulfillmentCreate' => ['fulfillment' => ['id' => 'gid://shopify/Fulfillment/9'], 'userErrors' => []]]
            : ['orders' => ['nodes' => [$this->shipOrder('#1', ['sw:S1'], ['OPEN'])]]]);

        $this->connector()->create('fulfilment', ['order_reference' => 'S1']);

        $this->assertArrayNotHasKey('trackingInfo', $this->sentWith('fulfillmentCreate')['variables']['fulfillment']);
    }

    public function test_shipping_needs_the_fulfilment_permissions(): void
    {
        $this->assertSame(['write_merchant_managed_fulfillment_orders', 'read_orders'], ShopifyConnector::requiredScopes('target', ['fulfilment']));
        $this->assertSame(['read_merchant_managed_fulfillment_orders', 'read_orders'], ShopifyConnector::requiredScopes('source', ['fulfilment']));
    }
}
