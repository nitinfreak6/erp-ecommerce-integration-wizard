<?php

namespace Tests\Feature;

use App\Connectors\Brightpearl\BrightpearlConnector;
use App\Connectors\ConnectorException;
use App\Connectors\ConnectorManager;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Brightpearl, with faked answers shaped like its API reference. It has not met a real account. */
class BrightpearlConnectorTest extends TestCase
{
    /** @var list<Request> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectors.brightpearl.retry_seconds' => 0]);
    }

    private function connector(array $over = []): BrightpearlConnector
    {
        return new BrightpearlConnector($over + [
            'api_domain' => 'ws-eu1.brightpearl.com', 'account_code' => 'acme', 'app_ref' => 'app-ref-123', 'account_token' => 'tok/en+123=',
        ]);
    }

    /** The handler gets method, path (after /public-api/acme/), query and body, and returns [response body, status = 200]. */
    private function fake(callable $handler): void
    {
        $this->sent = [];
        Http::swap(new Factory());
        Http::fake(function (Request $request) use ($handler) {
            $this->sent[] = $request;
            $parts = parse_url($request->url());
            parse_str($parts['query'] ?? '', $query);
            $path = ltrim(substr($parts['path'], strlen('/public-api/acme')), '/');
            $out = $handler($request->method(), $path, $query, $request->data());

            return Http::response($out[0], $out[1] ?? 200);
        });
    }

    /** A search answer: a list per row, plus the column names, as Brightpearl sends it. */
    private function search(array $columns, array $rows, bool $more = false, ?int $total = null): array
    {
        return ['response' => [
            'results' => array_map('array_values', $rows),
            'metaData' => ['columns' => array_map(fn ($c) => ['name' => $c], $columns), 'morePagesAvailable' => $more, 'resultsAvailable' => $total ?? count($rows)],
        ]];
    }

    private function sentTo(string $method, string $pathPart): ?Request
    {
        foreach (array_reverse($this->sent) as $r) {
            if ($r->method() === $method && str_contains(parse_url($r->url(), PHP_URL_PATH), $pathPart)) {
                return $r;
            }
        }

        return null;
    }

    public function test_capabilities_and_credentials(): void
    {
        $c = $this->connector();
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $c->readableEntities());
        $this->assertSame(['products', 'inventory'], $c->writableEntities());
        $this->assertSame(['api_domain', 'account_code', 'app_ref', 'account_token'], array_column(BrightpearlConnector::credentialFields(), 'key'));
        foreach (BrightpearlConnector::credentialFields() as $f) {
            $this->assertNotEmpty($f['question']);
        }

        $manager = app(ConnectorManager::class);
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $manager->transferable('brightpearl', 'shopify'));
        $this->assertSame(['products', 'inventory'], $manager->transferable('shopify', 'brightpearl'));
    }

    public function test_connection_sends_the_login_headers_to_the_accounts_address(): void
    {
        $this->fake(fn () => [['response' => []]]);

        $this->assertTrue($this->connector()->testConnection()->ok);

        $r = $this->sentTo('GET', '/price-list/');
        $this->assertStringStartsWith('https://ws-eu1.brightpearl.com/public-api/acme/product-service/price-list/', $r->url());
        $this->assertSame('app-ref-123', $r->header('brightpearl-app-ref')[0]);
        $this->assertSame('tok/en+123=', $r->header('brightpearl-account-token')[0]);
    }

    public function test_a_token_can_be_used_instead_of_the_app_login(): void
    {
        $this->fake(fn () => [['response' => []]]);

        $c = new BrightpearlConnector(['api_domain' => 'ws-eu1.brightpearl.com', 'account_code' => 'acme', 'access_token' => 'bearer-token-1']);
        $this->assertTrue($c->testConnection()->ok);
        $this->assertSame('Bearer bearer-token-1', $this->sent[0]->header('Authorization')[0]);
    }

    public function test_bad_logins_are_explained_and_odd_input_never_leaves_the_server(): void
    {
        $this->fake(fn () => [['errors' => [['code' => 'X', 'message' => 'no']]], 403]);
        $result = $this->connector()->testConnection();
        $this->assertFalse($result->ok);
        $this->assertStringContainsString('rejected', $result->message);

        // Only a Brightpearl server name is ever called.
        $this->fake(fn () => [['response' => []]]);
        foreach (['evil.example.com', 'ws-eu1.brightpearl.com.evil.com', '127.0.0.1', 'ws-eu1.brightpearl.com/../x'] as $domain) {
            $result = $this->connector(['api_domain' => $domain])->testConnection();
            $this->assertFalse($result->ok, $domain);
        }
        $this->assertFalse($this->connector(['app_ref' => "bad\r\nheader"])->testConnection()->ok);
        $this->assertFalse($this->connector(['account_code' => 'a/b'])->testConnection()->ok);
        $this->assertSame([], $this->sent, 'nothing was sent for any of those');

        $this->assertFalse($this->connector(['account_token' => ''])->testConnection()->ok);
    }

    public function test_it_reads_products_with_prices_variants_and_categories(): void
    {
        $this->fake(function ($m, $path, $q) {
            return match (true) {
                $path === 'product-service/product-search' => [$this->search(['productId'], [[101], [102]])],
                $path === 'product-service/product/101,102' => [['response' => [
                    ['id' => 101, 'identity' => ['sku' => 'MUG-1', 'barcode' => '5012345'], 'stock' => ['weight' => ['magnitude' => 0.4]],
                        'salesChannels' => [['productName' => 'Mug', 'description' => ['text' => '<p>A <b>nice</b> mug</p>'], 'categories' => [['categoryCode' => '12']]]], 'variations' => []],
                    ['id' => 102, 'identity' => ['sku' => 'TEE-M'], 'stock' => [],
                        'salesChannels' => [['productName' => 'Tee', 'categories' => []]],
                        'variations' => [['optionName' => 'Size', 'optionValue' => 'M'], ['optionName' => 'Colour', 'optionValue' => 'Red']]],
                ]]],
                $path === 'product-service/price-list/' => [['response' => [
                    ['id' => 1, 'priceListTypeCode' => 'SELL', 'currencyCode' => 'GBP'], ['id' => 2, 'priceListTypeCode' => 'BUY', 'currencyCode' => 'GBP'],
                ]]],
                $path === 'product-service/product-price/101,102/price-list/1' => [['response' => [
                    ['productId' => 101, 'quantityPrice' => ['1' => '9.99']], ['productId' => 102, 'quantityPrice' => ['1' => '15.00']],
                ]]],
                $path === 'product-service/product-price/101,102/price-list/2' => [['response' => [['productId' => 101, 'quantityPrice' => ['1' => '4.00']]]]],
                $path === 'product-service/brightpearl-category-search' => [$this->search(['id', 'name'], [[12, 'Kitchen']])],
                default => [['response' => []], 404],
            };
        });

        $records = $this->connector()->fetch('products', 10);

        $this->assertCount(2, $records);
        $this->assertSame(['source_ref' => '101', 'sku' => 'MUG-1', 'name' => 'Mug', 'price' => 9.99, 'cost' => 4.0, 'barcode' => '5012345', 'weight' => 0.4,
            'description' => 'A nice mug', 'category' => 'Kitchen'], $records[0]);
        $this->assertSame('M, Red', $records[1]['variant']);
        $this->assertNotEmpty($records[1]['note']);
        $this->assertSame(15.0, $records[1]['price']);
    }

    public function test_prices_that_cannot_be_read_do_not_stop_the_products(): void
    {
        $this->fake(fn ($m, $path) => match (true) {
            $path === 'product-service/product-search' => [$this->search(['productId'], [[1]])],
            $path === 'product-service/product/1' => [['response' => [['id' => 1, 'identity' => ['sku' => 'A'], 'salesChannels' => [['productName' => 'A']]]]]],
            $path === 'product-service/price-list/' => [['response' => [['id' => 1, 'priceListTypeCode' => 'SELL']]]],
            default => [['errors' => [['message' => 'nope']]], 400],
        });

        $r = $this->connector()->fetch('products', 5);
        $this->assertSame('A', $r[0]['sku']);
        $this->assertNull($r[0]['price']);
    }

    public function test_it_pages_through_searches_and_counts(): void
    {
        $this->fake(function ($m, $path, $q) {
            if ($path !== 'product-service/product-search') {
                return [['response' => []]];
            }
            if (($q['pageSize'] ?? 0) == 1) {
                return [$this->search(['productId'], [[1]], true, 450)];
            }

            return [$this->search(['productId'], [[(int) $q['firstResult']]], (int) $q['firstResult'] < 401)];
        });

        $this->assertSame(450, $this->connector()->count('products'));
        $ids = (new \ReflectionMethod($this->connector(), 'ids'))->invoke($this->connector(), 'product-service/product-search', 'productId', [], 10, 0);
        $this->assertSame([1, 201, 401], $ids, 'a page of 200 at a time');
    }

    public function test_it_reads_stock_per_warehouse(): void
    {
        $this->fake(fn ($m, $path) => match (true) {
            $path === 'product-service/product-search' => [$this->search(['productId', 'SKU', 'productName', 'stockTracked'], [[7, 'MUG-1', 'Mug', true], [8, 'GHOST', 'Ghost', false]])],
            $path === 'warehouse-service/warehouse-search' => [$this->search(['id', 'name'], [[2, 'Main warehouse']])],
            $path === 'warehouse-service/product-availability/7' => [['response' => ['7' => ['total' => ['onHand' => 9], 'warehouses' => ['2' => ['onHand' => 9, 'allocated' => 1]]]]]],
            default => [['response' => []]],
        });

        $rows = $this->connector()->fetch('inventory', 10);

        $this->assertSame([['source_ref' => '7|2', 'sku' => 'MUG-1', 'name' => 'Mug', 'location' => 'Main warehouse', 'quantity' => 9.0]], $rows);
    }

    public function test_it_reads_sales_orders_only(): void
    {
        $this->fake(function ($m, $path, $q) {
            return match (true) {
                $path === 'order-service/order-search' => [$this->search(['orderId'], [[500], [501]])],
                $path === 'order-service/order/500,501' => [['response' => [
                    ['id' => 500, 'orderTypeCode' => 'SO', 'reference' => 'SO-1', 'placedOn' => '2026-11-01T10:00:00.000Z', 'orderStatus' => ['name' => 'Shipped'],
                        'currency' => ['orderCurrencyCode' => 'GBP'], 'totalValue' => ['total' => '120.00'],
                        'parties' => ['customer' => ['addressFullName' => 'Ann Lee', 'email' => 'ann@x.test']],
                        'orderRows' => ['1' => ['productSku' => 'MUG-1', 'productName' => 'Mug', 'quantity' => ['magnitude' => '2'], 'rowValue' => ['rowNet' => ['value' => '20.00']]]]],
                    ['id' => 501, 'orderTypeCode' => 'PO', 'reference' => 'PO-1'],
                ]]],
                default => [['response' => []]],
            };
        });

        $orders = $this->connector()->fetch('orders', 10);
        $this->assertStringContainsString('orderTypeId=1', $this->sentTo('GET', 'order-search')->url(), 'only sales orders are asked for');
        $this->assertCount(1, $orders, 'a purchase order is left out');
        $this->assertSame('SO-1', $orders[0]['reference']);
        $this->assertSame(120.0, $orders[0]['total']);
        $this->assertSame('Ann Lee', $orders[0]['customer']['name']);
        $this->assertSame([['sku' => 'MUG-1', 'name' => 'Mug', 'quantity' => 2.0, 'price' => 10.0]], $orders[0]['lines']);
    }

    public function test_it_reads_shipments_with_tracking_and_carrier(): void
    {
        $this->fake(fn ($m, $path) => match (true) {
            $path === 'order-service/order-search' => [$this->search(['orderId'], [[500]])],
            $path === 'order-service/order/500' => [['response' => [['id' => 500, 'orderTypeCode' => 'SO', 'reference' => 'SO-1']]]],
            $path === 'warehouse-service/order/500/goods-note/goods-out/' => [['response' => [
                '56' => ['status' => ['shipped' => true, 'shippedOn' => '2026-11-03T09:00:00.000Z'], 'shipping' => ['reference' => 'TRK-9', 'shippingMethodId' => 4]],
                '57' => ['status' => ['shipped' => false], 'shipping' => ['reference' => 'NOT-YET']],
            ]]],
            $path === 'warehouse-service/shipping-method/' => [['response' => [['id' => 4, 'name' => 'DHL Express']]]],
            default => [['response' => []]],
        });

        $this->assertSame([[
            'source_ref' => '56', 'order_reference' => 'SO-1', 'date' => '2026-11-03T09:00:00.000Z', 'tracking' => 'TRK-9', 'carrier' => 'DHL Express', 'state' => 'shipped',
        ]], $this->connector()->fetch('fulfilment', 10));
    }

    public function test_products_are_planned_and_created_with_a_brand_tax_code_category_and_prices(): void
    {
        $this->fake(function ($m, $path, $q, $body) {
            return match (true) {
                $m === 'GET' && $path === 'product-service/product-search' => [$this->search(['productId', 'SKU', 'stockTracked'], ($q['SKU'] ?? '') === 'OLD-1' ? [[9, 'OLD-1', true]] : [])],
                $path === 'product-service/brand/' => [['response' => [['id' => 74, 'name' => 'House']]]],
                $path === 'accounting-service/tax-code/' => [['response' => [['id' => 7, 'code' => 'T20', 'rate' => '20.0000']]]],
                $path === 'product-service/brightpearl-category-search' => [$this->search(['id', 'name'], [[276, 'General'], [12, 'Kitchen']])],
                $path === 'product-service/price-list/' => [['response' => [['id' => 1, 'priceListTypeCode' => 'SELL'], ['id' => 2, 'priceListTypeCode' => 'BUY']]]],
                $m === 'POST' && $path === 'product-service/product/' => [['response' => 1045]],
                $m === 'PUT' && $path === 'product-service/product-price/1045/price-list' => [['response' => []]],
                default => [['response' => []], 404],
            };
        });
        $c = $this->connector();

        $plan = $c->plan('products', [
            ['source_ref' => '1', 'sku' => 'NEW-1', 'name' => 'New'], ['source_ref' => '2', 'sku' => 'OLD-1', 'name' => 'Old'],
        ]);
        $this->assertSame('create', $plan['1']['action']);
        $this->assertSame('skip', $plan['2']['action']);

        $id = $c->create('products', ['source_ref' => '1', 'sku' => 'NEW-1', 'name' => 'New', 'price' => 12.5, 'cost' => 5, 'barcode' => '123', 'weight' => 0.3, 'category' => 'Kitchen', 'description' => 'Nice'], []);

        $this->assertSame('1045', $id);
        $body = $this->sentTo('POST', 'product-service/product/')->data();
        $this->assertSame(74, $body['brandId']);
        $this->assertSame(['taxCode' => ['id' => 7]], $body['financialDetails']);
        $this->assertSame('NEW-1', $body['identity']['sku']);
        $this->assertTrue($body['stock']['stockTracked']);
        $this->assertSame('12', $body['salesChannels'][0]['categories'][0]['categoryCode']);
        $this->assertSame('New', $body['salesChannels'][0]['productName']);

        $prices = $this->sentTo('PUT', 'product-price/1045/price-list')->data()['priceLists'];
        $this->assertSame([1, 2], array_column($prices, 'priceListId'));
        $this->assertSame('12.5000', $prices[0]['quantityPrice']['1']);
        $this->assertSame('5.0000', $prices[1]['quantityPrice']['1']);

        // The chosen tax code wins over the first one.
        $c2 = $this->connector();
        $c2->create('products', ['source_ref' => '3', 'sku' => 'NEW-2', 'name' => 'Two'], ['tax_code' => '9']);
        $this->assertSame(9, $this->sentTo('POST', 'product-service/product/')->data()['financialDetails']['taxCode']['id']);
    }

    public function test_a_missing_brand_is_explained(): void
    {
        $this->fake(fn ($m, $path) => [['response' => []]]);

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessage('brand');
        $this->connector()->create('products', ['source_ref' => '1', 'sku' => 'A', 'name' => 'A'], []);
    }

    public function test_stock_is_a_first_count_only(): void
    {
        $this->fake(function ($m, $path, $q, $body) {
            return match (true) {
                $path === 'product-service/product-search' => [$this->search(['productId', 'SKU', 'stockTracked'], match ($q['SKU'] ?? '') {
                    'NEW-1' => [[7, 'NEW-1', true]], 'HAS-1' => [[8, 'HAS-1', true]], 'UNTRACKED' => [[9, 'UNTRACKED', false]], default => [],
                })],
                $path === 'warehouse-service/product-availability/8' => [['response' => ['8' => ['warehouses' => ['2' => ['onHand' => 5]]]]]],
                $path === 'warehouse-service/product-availability/7' => [['response' => ['7' => ['warehouses' => []]]]],
                $path === 'product-service/price-list/' => [['response' => [['id' => 1, 'priceListTypeCode' => 'SELL', 'currencyCode' => 'EUR']]]],
                $m === 'POST' && $path === 'warehouse-service/warehouse/2/stock-correction' => [['response' => [43]]],
                default => [['response' => []]],
            };
        });
        $c = $this->connector();
        $mapping = ['warehouse' => '2'];

        $plan = $c->plan('inventory', [
            ['source_ref' => 'a', 'sku' => 'NEW-1', 'quantity' => 4],
            ['source_ref' => 'b', 'sku' => 'HAS-1', 'quantity' => 4],
            ['source_ref' => 'c', 'sku' => 'NOPE', 'quantity' => 4],
            ['source_ref' => 'd', 'sku' => 'UNTRACKED', 'quantity' => 4],
            ['source_ref' => 'e', 'sku' => 'NEW-1', 'quantity' => -1],
            ['source_ref' => 'f', 'sku' => '', 'quantity' => 1],
            ['source_ref' => 'g', 'sku' => 'NEW-1', 'quantity' => 0],
        ], $mapping);

        $this->assertSame('create', $plan['a']['action']);
        $this->assertSame('skip', $plan['b']['action']);
        $this->assertSame('fail', $plan['c']['action']);
        $this->assertTrue($plan['c']['missing_product']);
        $this->assertSame('fail', $plan['d']['action']);
        $this->assertSame('fail', $plan['e']['action']);
        $this->assertSame('fail', $plan['f']['action']);
        $this->assertSame('skip', $plan['g']['action'], 'a quantity of 0 has nothing to count in');

        $this->assertSame('43', $c->create('inventory', ['source_ref' => 'a', 'sku' => 'NEW-1', 'quantity' => 4], $mapping));
        $body = $this->sentTo('POST', 'stock-correction')->data();
        $this->assertSame(7, $body['corrections'][0]['productId']);
        $this->assertEquals(4, $body['corrections'][0]['quantity']);
        $this->assertSame('EUR', $body['corrections'][0]['cost']['currency']);
    }

    public function test_a_warehouse_must_be_chosen_for_stock(): void
    {
        $this->fake(fn () => [['response' => []]]);

        $this->expectException(ConnectorException::class);
        $this->connector()->plan('inventory', [['source_ref' => 'a', 'sku' => 'X', 'quantity' => 1]], []);
    }

    public function test_orders_and_shipments_cannot_be_created_yet(): void
    {
        $this->expectException(ConnectorException::class);
        $this->connector()->create('orders', ['source_ref' => '1'], []);
    }

    public function test_a_busy_answer_is_retried_then_explained(): void
    {
        $this->fake(fn () => [['errors' => []], 503]);

        $result = $this->connector()->testConnection();

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('busy', $result->message);
        $this->assertCount(3, $this->sent, 'tried three times');
    }
}
