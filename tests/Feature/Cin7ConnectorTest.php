<?php

namespace Tests\Feature;

use App\Connectors\Cin7\Cin7Connector;
use App\Connectors\ConnectorException;
use App\Connectors\ConnectorManager;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class Cin7ConnectorTest extends TestCase
{
    private const ID = '704ef231-cd93-49c9-a201-26b4b5d0d35b';

    private const KEY = '0342a546-e0c2-0dff-f0be-6a5e17154033';

    /** @var list<Request> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectors.cin7.retry_seconds' => 0]);
    }

    private function connector(array $over = []): Cin7Connector
    {
        return new Cin7Connector($over + ['account_id' => self::ID, 'application_key' => self::KEY]);
    }

    /** Fake Cin7: the handler gets method, path (after /v2/), query and body, and returns [body, status = 200]. */
    private function fake(callable $handler): void
    {
        $this->sent = [];
        Http::swap(new Factory());
        Http::fake(function (Request $request) use ($handler) {
            $this->sent[] = $request;
            $parts = parse_url($request->url());
            parse_str($parts['query'] ?? '', $query);
            $path = ltrim(substr($parts['path'], strlen('/ExternalApi/v2')), '/');
            $out = $handler($request->method(), $path, $query, $request->data());

            return Http::response($out[0], $out[1] ?? 200);
        });
    }

    private function lastSent(string $method, string $path): Request
    {
        foreach (array_reverse($this->sent) as $r) {
            if ($r->method() === $method && str_contains(parse_url($r->url(), PHP_URL_PATH), "/v2/$path")) {
                return $r;
            }
        }
        $this->fail("No $method request to $path");
    }

    public function test_capabilities_credentials_and_pairs(): void
    {
        $c = $this->connector();
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $c->readableEntities());
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $c->writableEntities());
        $this->assertSame(['account_id', 'application_key'], array_column(Cin7Connector::credentialFields(), 'key'));
        foreach (Cin7Connector::credentialFields() as $f) {
            $this->assertNotEmpty($f['question']);
        }

        $manager = app(ConnectorManager::class);
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $manager->transferable('cin7', 'shopify'));
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $manager->transferable('cin7', 'woocommerce'));
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $manager->transferable('shopify', 'cin7'), 'a store can send Cin7 all four');
    }

    public function test_connection_sends_the_two_headers_to_the_fixed_address(): void
    {
        $this->fake(fn () => [['Company' => 'Acme Pty', 'Currency' => 'AUD']]);

        $result = $this->connector()->testConnection();

        $this->assertTrue($result->ok);
        $this->assertSame('Acme Pty', $result->details['company']);
        $r = $this->lastSent('GET', 'me');
        $this->assertStringStartsWith('https://inventory.dearsystems.com/ExternalApi/v2/me', $r->url());
        $this->assertSame(self::ID, $r->header('api-auth-accountid')[0]);
        $this->assertSame(self::KEY, $r->header('api-auth-applicationkey')[0]);
    }

    public function test_bad_keys_are_explained_and_malformed_ones_never_leave_the_server(): void
    {
        $this->fake(fn () => [['Exception' => 'x'], 403]);
        $this->assertStringContainsString('rejected the Account ID or application key', $this->connector()->testConnection()->message);

        Http::swap(new Factory());
        Http::fake();
        foreach ([['account_id' => "abc\r\nX-Evil: 1"], ['application_key' => 'short'], ['account_id' => ''], ['application_key' => '']] as $over) {
            $this->assertFalse($this->connector($over)->testConnection()->ok, json_encode($over));
        }
        Http::assertNothingSent();
    }

    public function test_a_busy_answer_is_waited_out_once_and_then_succeeds(): void
    {
        $this->sent = [];
        Http::swap(new Factory());
        Http::fake(['*' => Http::sequence()->push('', 429)->push(['Company' => 'Acme'], 200)]);

        $this->assertTrue($this->connector()->testConnection()->ok);

        Http::assertSentCount(2);
    }

    public function test_it_says_so_when_cin7_stays_busy(): void
    {
        $this->fake(fn () => ['', 429]);

        $this->assertStringContainsString('allows 60 requests a minute', $this->connector()->testConnection()->message);
        $this->assertCount(3, $this->sent);
    }

    public function test_products_are_counted_and_read_in_the_neutral_shape_with_weight_in_kilograms(): void
    {
        $this->fake(fn ($m, $path, $q) => [['Total' => 2, 'Page' => 1, 'Products' => [
            ['ID' => 'p1', 'SKU' => 'BREAD', 'Name' => 'Baked Bread', 'Category' => 'Bakery', 'PriceTier1' => 8.5, 'AverageCost' => 3.2, 'Barcode' => '123',
                'Weight' => 500, 'WeightUnits' => 'g', 'Description' => '<b>Fresh</b> daily', 'ShortDescription' => 'short'],
            ['ID' => 'p2', 'SKU' => 'CAKE', 'Name' => 'Cake', 'Category' => 'Bakery', 'PriceTier1' => 20, 'AverageCost' => 0, 'Barcode' => '', 'Weight' => 0, 'Description' => '', 'ShortDescription' => 'A cake'],
        ]]]);

        $c = $this->connector();
        $this->assertSame(2, $c->count('products'));

        $rows = $c->fetch('products', 10);
        $this->assertSame(['source_ref' => 'p1', 'sku' => 'BREAD', 'name' => 'Baked Bread', 'price' => 8.5, 'cost' => 3.2, 'barcode' => '123',
            'weight' => 0.5, 'description' => 'Fresh daily', 'category' => 'Bakery'], $rows[0]);
        $this->assertNull($rows[1]['weight']);
        $this->assertNull($rows[1]['barcode']);
        $this->assertSame('A cake', $rows[1]['description'], 'falls back to the short description');
        $this->assertCount(1, $c->fetch('products', 1, 1), 'offset and limit work on one page');
    }

    public function test_stock_is_read_per_location(): void
    {
        $this->fake(fn () => [['Total' => 2, 'ProductAvailabilityList' => [
            ['ID' => 'p1', 'SKU' => 'BREAD', 'Name' => 'Bread', 'Location' => 'Main', 'OnHand' => 10, 'Available' => 8],
            ['ID' => 'p1', 'SKU' => 'BREAD', 'Name' => 'Bread', 'Location' => 'Shop', 'OnHand' => 5, 'Available' => 5],
        ]]]);

        $rows = $this->connector()->fetch('inventory', 10);

        $this->assertSame(['BREAD', 'BREAD'], array_column($rows, 'sku'));
        $this->assertSame([10.0, 5.0], array_column($rows, 'quantity'));
        $this->assertSame(['Main', 'Shop'], array_column($rows, 'location'));
        $this->assertNotSame($rows[0]['source_ref'], $rows[1]['source_ref'], 'each location is its own line');
    }

    private function salesShop(): callable
    {
        $list = [
            ['SaleID' => 's1', 'OrderNumber' => 'SO-00001', 'Status' => 'ORDERED', 'OrderStatus' => 'AUTHORISED', 'OrderDate' => '2026-11-10T00:00:00', 'Customer' => 'Rock Star', 'CustomerCurrency' => 'AUD', 'InvoiceAmount' => 0, 'CombinedShippingStatus' => 'SHIPPED'],
            ['SaleID' => 's2', 'OrderNumber' => 'SO-00002', 'Status' => 'QUOTE', 'OrderStatus' => 'NOT AVAILABLE', 'Customer' => 'Quote Only'],
            ['SaleID' => 's3', 'OrderNumber' => 'SO-00003', 'Status' => 'VOIDED', 'OrderStatus' => 'VOIDED', 'Customer' => 'Gone'],
            ['SaleID' => 's4', 'OrderNumber' => 'SO-00004', 'Status' => 'ORDERED', 'OrderStatus' => 'AUTHORISED', 'OrderDate' => '2026-11-11T00:00:00', 'Customer' => 'Second', 'CustomerCurrency' => 'AUD', 'CombinedShippingStatus' => 'NOT SHIPPED'],
        ];
        $detail = [
            's1' => ['Customer' => 'Rock Star', 'Email' => 'rock@star.test', 'Order' => ['Total' => 150.5, 'Lines' => [
                ['SKU' => 'BREAD', 'Name' => 'Baked Bread', 'Quantity' => 3, 'Price' => 8.5], ['SKU' => 'CAKE', 'Name' => 'Cake', 'Quantity' => 1, 'Price' => 125]]],
                'Fulfilments' => [
                    ['TaskID' => 'f1', 'Ship' => ['Lines' => [['ShipmentDate' => '2026-11-12T00:00:00', 'Carrier' => 'DHL', 'TrackingNumber' => 'JD0146', 'IsShipped' => true]]]],
                    ['TaskID' => 'f2', 'Ship' => ['Lines' => []]],   // not shipped
                ]],
            's4' => ['Customer' => 'Second', 'Email' => null, 'Order' => ['Total' => 10, 'Lines' => [['SKU' => 'BREAD', 'Name' => 'Baked Bread', 'Quantity' => 1, 'Price' => 10]]], 'Fulfilments' => []],
        ];

        return fn ($m, $path, $q) => match (true) {
            $path === 'saleList' => [['Total' => 4, 'Page' => 1, 'SaleList' => $list]],
            $path === 'sale' => [$detail[$q['ID']]],
            default => [[]],
        };
    }

    public function test_only_real_orders_are_read_with_their_lines_and_customer(): void
    {
        $this->fake($this->salesShop());

        $orders = $this->connector()->fetch('orders', 10);

        $this->assertCount(2, $orders, 'the quote and the voided sale are not orders');
        $this->assertSame([
            'source_ref' => 's1', 'reference' => 'SO-00001', 'date' => '2026-11-10T00:00:00', 'state' => 'ORDERED', 'currency' => 'AUD', 'total' => 150.5,
            'customer' => ['name' => 'Rock Star', 'email' => 'rock@star.test'],
            'lines' => [['sku' => 'BREAD', 'name' => 'Baked Bread', 'quantity' => 3.0, 'price' => 8.5], ['sku' => 'CAKE', 'name' => 'Cake', 'quantity' => 1.0, 'price' => 125.0]],
        ], $orders[0]);
        $this->assertNull($orders[1]['customer']['email']);
    }

    public function test_only_shipped_fulfilments_become_shipments_with_tracking_and_the_order_number(): void
    {
        $this->fake($this->salesShop());

        $c = $this->connector();
        $shipments = $c->fetch('fulfilment', 10);

        $this->assertSame([[
            'source_ref' => 'f1', 'order_reference' => 'SO-00001', 'date' => '2026-11-12T00:00:00', 'tracking' => 'JD0146', 'carrier' => 'DHL', 'state' => 'shipped',
        ]], $shipments);
        $this->assertSame(1, $c->count('fulfilment'), 'counts the sales that have shipped');
    }

    public function test_product_plan_uses_one_product_list_for_all_skus(): void
    {
        $this->fake(fn () => [['Total' => 1, 'Products' => [['ID' => 'p1', 'SKU' => 'Bread']]]]);

        $plan = $this->connector()->plan('products', [
            ['source_ref' => '1', 'sku' => 'BREAD', 'name' => 'A'],   // same SKU, different case: exists
            ['source_ref' => '2', 'sku' => 'NEW', 'name' => 'B'],
            ['source_ref' => '3', 'sku' => '', 'name' => 'C'],
        ]);

        $this->assertSame(['skip', 'create', 'fail'], array_column($plan, 'action'));
        $this->assertCount(1, $this->sent, 'one call, not one per SKU');
    }

    public function test_a_product_is_created_with_the_required_fields_and_a_category_that_exists(): void
    {
        $this->fake(function ($m, $path) {
            return match (true) {
                $path === 'ref/category' && $m === 'GET' => [['Total' => 0, 'CategoryList' => []]],
                $path === 'ref/unit' => [['Total' => 2, 'UnitList' => [['Name' => 'Box'], ['Name' => 'Item']]]],
                $path === 'product' && $m === 'POST' => [['ID' => 'new-id']],
                default => [[]],
            };
        });

        $id = $this->connector()->create('products', [
            'name' => 'Mug', 'sku' => 'MUG-1', 'price' => 9.5, 'barcode' => '123', 'weight' => 0.5, 'description' => 'Nice', 'category' => 'Kitchen',
        ]);

        $this->assertSame('new-id', $id);
        $this->assertSame(['Name' => 'Kitchen'], $this->lastSent('POST', 'ref/category')->data(), 'the category is made first');
        $body = $this->lastSent('POST', 'product')->data();
        $this->assertSame(['MUG-1', 'Mug', 'Kitchen', 'Stock', 'FIFO', 'Item'], [$body['SKU'], $body['Name'], $body['Category'], $body['Type'], $body['CostingMethod'], $body['UOM']]);
        $this->assertSame([9.5, '123', 0.5, 'Nice'], [$body['PriceTier1'], $body['Barcode'], $body['Weight'], $body['Description']]);
    }

    public function test_an_existing_category_is_reused_and_a_missing_one_falls_back_to_general(): void
    {
        $this->fake(fn ($m, $path, $q) => match (true) {
            $path === 'ref/category' && $m === 'GET' => [['CategoryList' => [['Name' => ($q['Name'] ?? '') === 'General' ? 'General' : 'Kitchen']]]],
            $path === 'ref/unit' => [['UnitList' => [['Name' => 'Each']]]],
            $path === 'product' => [['Products' => [['ID' => 'p']]]],
            default => [[]],
        });

        $c = $this->connector();
        $c->create('products', ['name' => 'A', 'sku' => 'A', 'category' => 'kitchen']);
        $c->create('products', ['name' => 'B', 'sku' => 'B']);

        $posts = array_values(array_filter($this->sent, fn ($r) => $r->method() === 'POST'));
        $this->assertCount(2, $posts, 'two products and no new categories');
        $this->assertSame('Each', $posts[0]->data()['UOM'], 'the first unit when there is no "Item"');
        $this->assertSame('General', $posts[1]->data()['Category']);
    }

    public function test_cin7s_own_complaint_is_shown(): void
    {
        $this->fake(fn () => [['Exception' => 'Product with this SKU already exists.'], 400]);

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessage('Cin7 Core said: Product with this SKU already exists.');
        $this->connector()->create('products', ['name' => 'A', 'sku' => 'A', 'category' => 'X']);
    }

    public function test_only_products_can_be_written(): void
    {
        $this->expectException(ConnectorException::class);
        $this->connector()->plan('orders', []);
    }

    public function test_stock_is_a_first_count_into_the_chosen_location(): void
    {
        $this->fake(function ($m, $path, $q, $body) {
            return match (true) {
                $path === 'ref/location' => [['LocationList' => [['ID' => 'loc-1', 'Name' => 'Main Warehouse']]]],
                $path === 'product' => [['Products' => [
                    ['ID' => 'p-new', 'SKU' => 'NEW-1', 'AverageCost' => 3.5], ['ID' => 'p-has', 'SKU' => 'HAS-1', 'AverageCost' => 2.0],
                ], 'Total' => 2]],
                $path === 'ref/productavailability' => [['ProductAvailabilityList' => [['SKU' => 'HAS-1', 'Location' => 'Main Warehouse', 'OnHand' => 5]], 'Total' => 1]],
                $path === 'ref/account' => [['AccountsList' => [['Code' => '5000', 'Name' => 'Cost of Goods Sold', 'Status' => 'ACTIVE'], ['Code' => '5100', 'Name' => 'Stock Adjustments', 'Status' => 'ACTIVE']]]],
                $m === 'POST' && $path === 'stockadjustment' => [['TaskID' => 'task-9']],
                default => [[], 404],
            };
        });
        $c = $this->connector();
        $mapping = ['warehouse' => 'loc-1'];

        $this->assertSame([['key' => 'warehouse', 'label' => 'Location that receives the stock', 'lookup' => 'warehouses', 'required' => true,
            'help' => 'Stock is counted into this Cin7 Core location.']], $c->mappingFields(['products', 'inventory']));
        $this->assertSame([], $c->mappingFields(['products']));

        $plan = $c->plan('inventory', [
            ['source_ref' => 'a', 'sku' => 'NEW-1', 'quantity' => 4],
            ['source_ref' => 'b', 'sku' => 'HAS-1', 'quantity' => 4],
            ['source_ref' => 'c', 'sku' => 'NOPE', 'quantity' => 4],
            ['source_ref' => 'd', 'sku' => 'NEW-1', 'quantity' => -2],
            ['source_ref' => 'z', 'sku' => 'NEW-1', 'quantity' => 0],
        ], $mapping);
        $this->assertSame('create', $plan['a']['action']);
        $this->assertSame('skip', $plan['b']['action']);
        $this->assertSame('fail', $plan['c']['action']);
        $this->assertTrue($plan['c']['missing_product']);
        $this->assertSame('fail', $plan['d']['action']);
        $this->assertSame('skip', $plan['z']['action'], 'a quantity of 0 has nothing to count in');

        $this->assertSame('task-9', $c->create('inventory', ['source_ref' => 'a', 'sku' => 'NEW-1', 'quantity' => 4], $mapping));
        $body = $this->lastSent('POST', 'stockadjustment')->data();
        $this->assertSame('COMPLETED', $body['Status']);
        $this->assertSame('5100', $body['Account'], 'the account named for adjustments is preferred');
        $this->assertSame('p-new', $body['Lines'][0]['ProductID']);
        $this->assertSame('loc-1', $body['Lines'][0]['LocationID']);
        $this->assertEquals(4, $body['Lines'][0]['Quantity']);
        $this->assertEquals(3.5, $body['Lines'][0]['UnitCost']);
    }

    public function test_stock_needs_a_known_location(): void
    {
        $this->fake(fn ($m, $path) => $path === 'ref/location' ? [['LocationList' => [['ID' => 'loc-1', 'Name' => 'Main']]]] : [[], 404]);

        $this->expectException(ConnectorException::class);
        $this->connector()->plan('inventory', [['source_ref' => 'a', 'sku' => 'X', 'quantity' => 1]], ['warehouse' => 'nope']);
    }
}
