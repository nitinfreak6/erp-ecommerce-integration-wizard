<?php

namespace Tests\Feature;

use App\Connectors\Cin7\Cin7Connector;
use App\Connectors\ConnectorException;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncSession;
use App\Models\User;
use App\Services\SyncEngine;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeConnector;
use Tests\TestCase;

/**
 * Orders and shipments INTO Cin7 Core. The fake answers the way a real account did (field names, the required
 * customer fields, a note change needing the customer, voiding a sale).
 */
class Cin7OrdersTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = ['account_id' => '704ef231-cd93-49c9-a201-26b4b5d0d35b', 'application_key' => '0342a546-e0c2-0dff-f0be-6a5e17154033'];

    /** @var list<Request> */
    private array $sent = [];

    /** @var list<array<string,mixed>> */
    private array $sales = [];

    /** @var list<array<string,mixed>> */
    private array $customers = [];

    /** @var list<array<string,mixed>> */
    private array $products = [];

    private bool $refuseLines = false;

    private bool $refuseVoid = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sales = $this->customers = [];
        $this->products = [['ID' => 'p-mug', 'SKU' => 'MUG', 'AverageCost' => 2.0], ['ID' => 'p-pen', 'SKU' => 'PEN', 'AverageCost' => 0]];
        $this->fake();
    }

    private function fake(): void
    {
        $this->sent = [];
        Http::swap(new Factory());
        Http::fake(function (Request $request) {
            $this->sent[] = $request;
            $parts = parse_url($request->url());
            parse_str($parts['query'] ?? '', $q);
            $path = ltrim(substr((string) $parts['path'], strlen('/ExternalApi/v2')), '/');
            $body = $request->method() === 'GET' ? [] : $request->data();

            return match ($request->method().' '.$path) {
                'GET me' => Http::response(['Company' => 'Acme', 'Currency' => 'INR']),
                'GET product' => Http::response(['Total' => count($this->products), 'Products' => $this->products]),
                'GET ref/tax' => Http::response(['Total' => 3, 'TaxRuleList' => [
                    ['Name' => 'Tax Exempt', 'IsActive' => true, 'IsTaxForSale' => true, 'TaxPercent' => 0.0],
                    ['Name' => 'GST 18', 'IsActive' => true, 'IsTaxForSale' => true, 'TaxPercent' => 18.0],
                    ['Name' => 'Tax on Purchases', 'IsActive' => true, 'IsTaxForSale' => false, 'TaxPercent' => 5.0],
                ]]),
                'GET ref/category' => Http::response(['CategoryList' => [['Name' => 'General']]]),
                'GET ref/unit' => Http::response(['UnitList' => [['Name' => 'Item']]]),
                'POST product' => $this->addProduct($body),
                'GET ref/location' => Http::response(['LocationList' => [['ID' => 'loc-1', 'Name' => 'Main Warehouse']]]),
                'GET ref/paymentterm' => Http::response(['Total' => 2, 'PaymentTermList' => [
                    ['Name' => '7 days', 'IsActive' => false, 'IsDefault' => false], ['Name' => '30 days', 'IsActive' => true, 'IsDefault' => false],
                ]]),
                'GET ref/account' => Http::response(['AccountsList' => [
                    ['Code' => '260', 'Name' => 'Other Revenue', 'Type' => 'REVENUE', 'Status' => 'ACTIVE'],
                    ['Code' => '200', 'Name' => 'Sales', 'Type' => 'REVENUE', 'Status' => 'ACTIVE'],
                    ['Code' => '610', 'Name' => 'Accounts Receivable', 'Type' => 'CURRENT', 'Status' => 'ACTIVE', 'SystemAccount' => 'Accounts receivable'],
                ]]),
                'GET saleList' => Http::response(['SaleList' => array_values(array_filter($this->sales, fn ($s) => ! isset($q['Search'])
                    || str_contains(strtolower(($s['CustomerReference'] ?? '').' '.$s['OrderNumber']), strtolower($q['Search']))))]),
                'GET sale' => Http::response($this->sale($q['ID'])),
                'GET customer' => Http::response(['CustomerList' => array_values(array_filter($this->customers, fn ($c) => str_contains(strtolower($c['Name']), strtolower($q['Name']))))]),
                'GET ref/productavailability' => Http::response(['Total' => 0, 'ProductAvailabilityList' => []]),
                'POST stockadjustment' => Http::response(['TaskID' => 'task-1']),
                'POST customer' => $this->addCustomer($body),
                'POST sale' => $this->addSale($body),
                'POST sale/order' => $this->refuseLines ? Http::response([['ErrorCode' => 400, 'Exception' => 'Tax rule is not allowed.']], 400) : Http::response($body),
                'DELETE sale' => $this->refuseVoid ? Http::response([], 500) : Http::response(['ID' => $q['ID']]),
                'PUT sale' => isset($body['CustomerID']) ? Http::response($body) : Http::response([['Exception' => "'CustomerID' or 'Customer' name field is required."]], 400),
                default => Http::response([], 404),
            };
        });
    }

    private function addCustomer(array $body)
    {
        $this->customers[] = ['ID' => 'c-'.(count($this->customers) + 1), 'Name' => $body['Name'], 'Currency' => $body['Currency']];

        return Http::response(['CustomerList' => [end($this->customers)]]);
    }

    private function addSale(array $body)
    {
        $n = count($this->sentTo('POST', 'sale'));
        $this->existing("s-new-{$n}", "SO-9000{$n}", $body['CustomerReference'] ?? null, ['Note' => $body['Note'] ?? null]);

        return Http::response(['ID' => "s-new-{$n}"]);
    }

    private function addProduct(array $body)
    {
        $this->products[] = ['ID' => 'p-'.strtolower($body['SKU']), 'SKU' => $body['SKU'], 'AverageCost' => 0];

        return Http::response(['Products' => [['ID' => 'p-'.strtolower($body['SKU'])]]]);
    }

    /** @return array<string,mixed> */
    private function sale(string $id): array
    {
        foreach ($this->sales as $s) {
            if ($s['SaleID'] === $id) {
                return ['CustomerID' => 'c-9', 'Note' => $s['Note'] ?? null, 'CustomerReference' => $s['CustomerReference'] ?? null,
                    'Order' => ['Lines' => [], 'Total' => 1], 'Fulfilments' => $s['Fulfilments'] ?? []];
            }
        }

        return [];
    }

    private function existing(string $id, string $number, ?string $reference = null, array $over = []): void
    {
        $this->sales[] = $over + ['SaleID' => $id, 'OrderNumber' => $number, 'CustomerReference' => $reference, 'Status' => 'ORDERING', 'OrderStatus' => 'DRAFT', 'CombinedShippingStatus' => 'NOT AVAILABLE'];
    }

    /** @return list<Request> */
    private function sentTo(string $method, string $path): array
    {
        return array_values(array_filter($this->sent, fn ($r) => $r->method() === $method && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), "/v2/$path")));
    }

    private function connector(): Cin7Connector
    {
        return new Cin7Connector(self::KEYS);
    }

    private function order(string $reference, array $over = []): array
    {
        return $over + ['source_ref' => $reference, 'reference' => $reference, 'date' => '2026-11-20T14:30:00+05:30', 'currency' => 'INR', 'total' => 23.6,
            'customer' => ['name' => 'Ann Lee', 'email' => 'ann@shop.test'], 'lines' => [['sku' => 'MUG', 'name' => 'Mug', 'quantity' => 2.0, 'price' => 10.0]]];
    }

    private const MAP = ['tax_code' => 'GST 18'];

    public function test_orders_ask_for_a_tax_rule_and_offer_only_sales_ones(): void
    {
        $c = $this->connector();

        $this->assertSame(['warehouse', 'tax_code'], array_column($c->mappingFields(['inventory', 'orders']), 'key'));
        $this->assertSame([], $c->mappingFields(['products', 'fulfilment']));
        $this->assertSame(['Tax Exempt' => 'Tax Exempt (0%)', 'GST 18' => 'GST 18 (18%)'], $c->lookups()['tax_codes']);

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessage('tax rule');
        $c->plan('orders', [$this->order('A1')], []);
    }

    public function test_the_order_plan_checks_duplicates_currency_and_lines(): void
    {
        $this->existing('s-1', 'SO-00001', 'SHOP-1');
        $this->existing('s-2', 'SO-00002');
        $this->existing('s-3', 'SO-00003', 'SHOP-3', ['Status' => 'VOIDED']);
        $this->existing('s-4', 'SO-00004', 'SHOP-10');

        $plan = $this->connector()->plan('orders', [
            $this->order('shop-1'),                                       // there, as the original number
            $this->order('SO-00002'),                                     // there, as Cin7's own number
            $this->order('SHOP-3'),                                       // only a voided sale has it
            $this->order('SHOP-100'),                                     // a longer number than SHOP-10
            $this->order('USD-1', ['currency' => 'usd']),
            $this->order('NOSKU-1', ['lines' => [['sku' => null, 'name' => 'Gift wrap', 'quantity' => 1, 'price' => 1]]]),
            $this->order('MISS-1', ['lines' => [['sku' => 'MUG', 'quantity' => 1], ['sku' => 'LAMP', 'quantity' => 1], ['sku' => 'LAMP', 'quantity' => 2]]]),
        ], self::MAP);

        $this->assertSame(['skip', 'skip', 'create', 'create', 'fail', 'fail', 'fail'], array_values(array_column($plan, 'action')));
        $this->assertStringContainsString('This order is in USD, but this Cin7 Core account works in INR', $plan['USD-1']['reason']);
        $this->assertStringContainsString('no SKU', $plan['NOSKU-1']['reason']);
        $this->assertSame('Not a product in Cin7 Core yet: LAMP. Transfer products first.', $plan['MISS-1']['reason']);
        $this->assertSame(['LAMP'], $plan['MISS-1']['missing_skus']);
        $this->assertArrayNotHasKey('missing_skus', $plan['USD-1'], 'a wrong currency is not something a product transfer can fix');
    }

    public function test_an_order_arrives_as_a_draft_with_its_original_number_and_tax(): void
    {
        $id = $this->connector()->create('orders', $this->order('SHOP-7'), self::MAP);

        $this->assertSame('s-new-1', $id);
        $customer = $this->sentTo('POST', 'customer')[0]->data();
        $this->assertEquals(['Name' => 'Ann Lee', 'Status' => 'Active', 'Currency' => 'INR', 'TaxRule' => 'GST 18', 'PaymentTerm' => '30 days',
            'AccountReceivable' => '610', 'RevenueAccount' => '200', 'Contacts' => [['Name' => 'Ann Lee', 'Email' => 'ann@shop.test', 'Default' => true]]], $customer);

        $sale = $this->sentTo('POST', 'sale')[0]->data();
        $this->assertSame(['c-1', 'SHOP-7', '2026-11-20T09:00:00'], [$sale['CustomerID'], $sale['CustomerReference'], $sale['SaleOrderDate']]);
        $this->assertStringStartsWith('Imported by Free Sync Wizard from order SHOP-7.', $sale['Note']);

        $order = $this->sentTo('POST', 'sale/order')[0]->data();
        $this->assertSame(['s-new-1', 'DRAFT'], [$order['SaleID'], $order['Status']], 'a draft: nothing is reserved or invoiced');
        $this->assertArrayNotHasKey('AutoPickPackShipMode', $order);
        $this->assertEquals(['ProductID' => 'p-mug', 'SKU' => 'MUG', 'Name' => 'Mug', 'Quantity' => 2, 'Price' => 10, 'Tax' => 3.6, 'TaxRule' => 'GST 18', 'Total' => 20], $order['Lines'][0]);
        $this->assertSame([], $this->sentTo('PUT', 'sale'));
        $this->assertSame([], $this->sentTo('DELETE', 'sale'));
    }

    public function test_an_existing_customer_is_used_and_each_customer_is_looked_up_once(): void
    {
        $this->customers = [['ID' => 'c-ann-b', 'Name' => 'Ann Lee-Brown', 'Currency' => 'INR'], ['ID' => 'c-ann', 'Name' => 'ann lee', 'Currency' => 'INR']];
        $c = $this->connector();

        $c->create('orders', $this->order('A-1'), self::MAP);
        $c->create('orders', $this->order('A-2'), self::MAP);

        $this->assertSame([], $this->sentTo('POST', 'customer'));
        $this->assertSame('c-ann', $this->sentTo('POST', 'sale')[1]->data()['CustomerID'], 'only the exact name, whatever the capitals');
        $this->assertCount(1, $this->sentTo('GET', 'customer'));
    }

    public function test_a_customer_in_another_currency_is_not_given_the_order(): void
    {
        $this->customers = [['ID' => 'c-us', 'Name' => 'Ann Lee', 'Currency' => 'USD']];

        try {
            $this->connector()->create('orders', $this->order('A-1'), self::MAP);
            $this->fail('expected a refusal');
        } catch (ConnectorException $e) {
            $this->assertStringContainsString('set up in USD', $e->getMessage());
        }
        $this->assertSame([], $this->sentTo('POST', 'sale'));
    }

    public function test_nothing_is_made_when_a_line_is_not_a_cin7_product(): void
    {
        try {
            $this->connector()->create('orders', $this->order('A-1', ['lines' => [['sku' => 'MUG', 'quantity' => 1], ['sku' => 'LAMP', 'quantity' => 1]]]), self::MAP);
            $this->fail('expected a refusal');
        } catch (ConnectorException $e) {
            $this->assertStringContainsString('LAMP', $e->getMessage());
        }
        $this->assertSame([], array_filter($this->sent, fn ($r) => $r->method() !== 'GET'));
    }

    public function test_if_cin7_refuses_the_lines_the_empty_sale_is_voided(): void
    {
        $this->refuseLines = true;

        try {
            $this->connector()->create('orders', $this->order('A-1'), self::MAP);
            $this->fail('expected the refusal');
        } catch (ConnectorException $e) {
            $this->assertSame('Cin7 Core said: Tax rule is not allowed.', $e->getMessage());
        }
        $void = $this->sentTo('DELETE', 'sale')[0]->url();
        $this->assertStringContainsString('ID=s-new-1', $void);
        $this->assertStringContainsString('Void=true', $void, 'voided, which Cin7 keeps on record');
    }

    public function test_if_the_empty_sale_cannot_be_voided_the_visitor_is_told(): void
    {
        $this->refuseLines = $this->refuseVoid = true;

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessage('An empty sale for order A-1 was left in Cin7 Core');
        $this->connector()->create('orders', $this->order('A-1'), self::MAP);
    }

    public function test_the_shipment_plan_knows_what_is_there_and_what_is_already_shipped(): void
    {
        $this->existing('s-1', 'SO-00001', 'SHOP-1');
        $this->existing('s-2', 'SO-00002', 'SHOP-2', ['CombinedShippingStatus' => 'SHIPPED']);
        $this->existing('s-3', 'SO-00003', 'SHOP-3', ['Note' => "Imported\nShipped with DHL. Moved by Free Sync Wizard."]);
        $this->existing('s-4', 'SO-00004', 'SHOP-4', ['CombinedShippingStatus' => 'NOT SHIPPED']);
        $ship = fn (string $order) => ['source_ref' => $order, 'order_reference' => $order, 'carrier' => 'DHL', 'tracking' => 'T1'];

        $plan = $this->connector()->plan('fulfilment', array_map($ship, ['SHOP-1', 'SHOP-2', 'SHOP-3', 'SHOP-4', 'NOPE']));

        $this->assertSame(['create', 'skip', 'skip', 'create', 'fail'], array_values(array_column($plan, 'action')));
        $this->assertTrue($plan['NOPE']['missing_order']);
    }

    public function test_a_shipment_is_added_to_the_note_and_nothing_else_is_changed(): void
    {
        $this->existing('s-1', 'SO-00001', 'SHOP-1', ['Note' => 'Leave with the neighbour.']);

        $this->connector()->create('fulfilment', ['order_reference' => 'SHOP-1', 'date' => '2026-11-21', 'carrier' => 'DHL', 'tracking' => 'TRK-9']);

        $put = $this->sentTo('PUT', 'sale')[0]->data();
        $this->assertSame(['ID', 'CustomerID', 'Note'], array_keys($put));
        $this->assertSame("Leave with the neighbour.\nShipped on 2026-11-21 with DHL. Tracking number: TRK-9. Moved by Free Sync Wizard.", $put['Note']);
        $this->assertSame(['PUT'], array_values(array_unique(array_map(fn ($r) => $r->method(), array_filter($this->sent, fn ($r) => $r->method() !== 'GET')))),
            'no fulfilment, pick, pack or ship call: stock is not touched');
    }

    public function test_an_imported_order_is_read_back_under_its_original_number(): void
    {
        $this->existing('s-1', 'SO-00001', 'SHOP-1', ['Note' => 'Imported by Free Sync Wizard from order SHOP-1.', 'Status' => 'ORDERED', 'OrderStatus' => 'AUTHORISED']);
        $this->existing('s-2', 'SO-00002', 'THEIR-PO-55', ['Note' => 'Phone order', 'Status' => 'ORDERED', 'OrderStatus' => 'AUTHORISED']);

        $this->assertSame(['SHOP-1', 'SO-00002'], array_column($this->connector()->fetch('orders', 10), 'reference'),
            'a customer\'s own purchase order number is not mistaken for the order number');
    }

    public function test_the_currency_warning_on_stock_cost_survives_when_the_same_transfer_creates_the_product(): void
    {
        $this->seed(PlatformSeeder::class);
        FakeConnector::reset();
        config(['connectors.platforms.shopify.connector' => FakeConnector::class]);
        FakeConnector::$data = [
            'products' => [['source_ref' => 'p1', 'sku' => 'LAMP', 'name' => 'Lamp', 'price' => 30.0]],
            'inventory' => [['source_ref' => 'i1', 'sku' => 'LAMP', 'name' => 'Lamp', 'location' => 'Shopify', 'quantity' => 4.0, 'cost' => 40.0, 'cost_currency' => 'USD']],
        ];
        $user = User::create(['name' => 'S', 'email' => 's@acme.test']);
        $session = SyncSession::create([
            'user_id' => $user->id, 'lead_id' => Lead::create(['user_id' => $user->id, 'name' => 'S', 'email' => $user->email, 'status' => 'new'])->id,
            'source_platform_id' => Platform::where('slug', 'shopify')->value('id'), 'target_platform_id' => Platform::where('slug', 'cin7')->value('id'),
            'entities' => ['products', 'inventory'], 'current_step' => 6,
        ]);
        $session->forceFill(['source_credentials' => ['token' => 'good-token'], 'target_credentials' => self::KEYS,
            'selection' => ['counts' => ['products' => 1, 'inventory' => 1], 'dry_run_hash' => null], 'mapping' => ['warehouse' => 'loc-1']])->save();
        $stockNote = fn (string $mode) => (string) $session->runs()->where('mode', $mode)->where('entity', 'inventory')->firstOrFail()->records()->value('message');

        app(SyncEngine::class)->dryRun($session->fresh());
        $this->assertStringStartsWith('Not converted: stock costs in USD', $stockNote('dry_run'));

        app(SyncEngine::class)->queueLive($session->fresh());
        app(SyncEngine::class)->runQueued($session->fresh());

        $this->assertStringStartsWith('Not converted: stock costs in USD', $stockNote('live'));
        $this->assertSame(40.0, (float) $this->sentTo('POST', 'stockadjustment')[0]->data()['Lines'][0]['UnitCost']);
    }

    public function test_one_transfer_can_create_the_products_then_the_order_then_its_shipment(): void
    {
        $this->seed(PlatformSeeder::class);
        FakeConnector::reset();
        config(['connectors.platforms.shopify.connector' => FakeConnector::class]);
        FakeConnector::$data = [
            'products' => [['source_ref' => 'p1', 'sku' => 'LAMP', 'name' => 'Lamp', 'price' => 30.0, 'cost' => 12.0, 'barcode' => null, 'weight' => null, 'description' => null, 'category' => null]],
            'orders' => [$this->order('SHOP-50', ['lines' => [['sku' => 'LAMP', 'name' => 'Lamp', 'quantity' => 1, 'price' => 30.0]]]),
                $this->order('SHOP-51', ['lines' => [['sku' => 'NOT-MOVED', 'name' => 'x', 'quantity' => 1, 'price' => 1.0]]])],
            'fulfilment' => [['source_ref' => 'f1', 'order_reference' => 'SHOP-50', 'date' => '2026-11-22', 'carrier' => 'DHL', 'tracking' => 'T', 'state' => 'shipped']],
        ];
        $user = User::create(['name' => 'S', 'email' => 's@acme.test']);
        $session = SyncSession::create([
            'user_id' => $user->id, 'lead_id' => Lead::create(['user_id' => $user->id, 'name' => 'S', 'email' => $user->email, 'status' => 'new'])->id,
            'source_platform_id' => Platform::where('slug', 'shopify')->value('id'), 'target_platform_id' => Platform::where('slug', 'cin7')->value('id'),
            'entities' => ['products', 'orders', 'fulfilment'], 'current_step' => 6,
        ]);
        $session->forceFill(['source_credentials' => ['token' => 'good-token'], 'target_credentials' => self::KEYS,
            'selection' => ['counts' => ['products' => 1, 'orders' => 2, 'fulfilment' => 1], 'dry_run_hash' => null], 'mapping' => self::MAP])->save();

        app(SyncEngine::class)->dryRun($session->fresh());

        $orders = $session->runs()->where('mode', 'dry_run')->where('entity', 'orders')->firstOrFail();
        $this->assertSame([1, 1], [$orders->created, $orders->failed],
            'the order whose product this transfer creates would go in; the one needing another product would not');
        $this->assertStringContainsString('NOT-MOVED', (string) $orders->records()->where('status', 'failed')->value('message'));
        $this->assertSame(1, (int) $session->runs()->where('mode', 'dry_run')->where('entity', 'fulfilment')->value('created'), 'its shipment would follow');
        $this->assertSame([], array_filter($this->sent, fn ($r) => $r->method() !== 'GET'), 'a dry run writes nothing');

        // And for real: product, then the draft order for it, then the shipment noted on that order.
        app(SyncEngine::class)->queueLive($session->fresh());
        app(SyncEngine::class)->runQueued($session->fresh());

        $live = $session->runs()->where('mode', 'live')->orderBy('id')->get()->mapWithKeys(fn ($r) => [$r->entity => [$r->created, $r->failed]])->all();
        $this->assertSame(['products' => [1, 0], 'orders' => [1, 1], 'fulfilment' => [1, 0]], $live);
        $this->assertSame('p-lamp', $this->sentTo('POST', 'sale/order')[0]->data()['Lines'][0]['ProductID']);
        $this->assertStringContainsString('Moved by Free Sync Wizard', $this->sentTo('PUT', 'sale')[0]->data()['Note']);
    }
}
