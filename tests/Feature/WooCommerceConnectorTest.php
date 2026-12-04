<?php

namespace Tests\Feature;

use App\Connectors\ConnectorException;
use App\Connectors\WooCommerce\WooCommerceConnector;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WooCommerceConnectorTest extends TestCase
{
    /** @var list<Request> */
    private array $sent = [];

    private function connector(string $role = 'target', array $entities = ['products', 'inventory'], string $url = 'https://shop.test'): WooCommerceConnector
    {
        return new WooCommerceConnector(['url' => $url, 'consumer_key' => 'ck_1', 'consumer_secret' => 'cs_1'], ['role' => $role, 'entities' => $entities]);
    }

    /**
     * Fake shop. The handler gets method, path (after /wc/v3/), query and body,
     * and returns [body, status = 200, headers = []].
     */
    private function fake(callable $handler): void
    {
        $this->sent = [];
        Http::swap(new Factory());
        Http::fake(function (Request $request) use ($handler) {
            $this->sent[] = $request;
            $parts = parse_url($request->url());
            parse_str($parts['query'] ?? '', $query);
            $path = str_contains($request->url(), 'rest_route=')
                ? ltrim(substr(urldecode($query['rest_route']), strlen('/wc/v3')), '/')
                : ltrim(substr($parts['path'], strpos($parts['path'], '/wp-json/wc/v3') + strlen('/wp-json/wc/v3')), '/');
            unset($query['rest_route']);
            $out = $handler($request->method(), $path, $query, $request->data());

            return Http::response($out[0], $out[1] ?? 200, $out[2] ?? []);
        });
    }

    private function lastWith(string $method, string $needle): Request
    {
        foreach (array_reverse($this->sent) as $r) {
            if ($r->method() === $method && str_contains($r->url(), $needle)) {
                return $r;
            }
        }
        $this->fail("No $method request to $needle");
    }

    public function test_capabilities_and_credential_fields(): void
    {
        $c = $this->connector();
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $c->readableEntities());
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $c->writableEntities());
        $this->assertSame(['url', 'consumer_key', 'consumer_secret'], array_column(WooCommerceConnector::credentialFields(), 'key'));

        $this->expectException(ConnectorException::class);
        $c->count('customers');
    }

    public function test_connection_uses_basic_auth_over_https_and_checks_write_access_for_a_target(): void
    {
        $this->fake(fn ($m, $path) => $path === 'products/batch' ? [['create' => [], 'update' => [], 'delete' => []]] : [[]]);

        $result = $this->connector('target')->testConnection();

        $this->assertTrue($result->ok);
        $request = $this->lastWith('GET', '/wp-json/wc/v3/products');
        $this->assertSame('Basic '.base64_encode('ck_1:cs_1'), $request->header('Authorization')[0]);
        $this->assertStringNotContainsString('cs_1', $request->url(), 'secrets never go in the URL over https');
        $this->lastWith('POST', 'products/batch');
    }

    public function test_read_only_keys_are_refused_for_a_target_but_fine_for_a_source(): void
    {
        $this->fake(fn ($m, $path) => $path === 'products/batch' ? [['code' => 'woocommerce_rest_cannot_create'], 401] : [[]]);

        $target = $this->connector('target')->testConnection();
        $this->assertFalse($target->ok);
        $this->assertStringContainsString('Read/Write', $target->message);

        $this->assertTrue($this->connector('source')->testConnection()->ok);
    }

    public function test_common_failures_are_explained(): void
    {
        $this->fake(fn () => [['code' => 'woocommerce_rest_cannot_view', 'message' => 'Sorry'], 401]);
        $this->assertStringContainsString('rejected the API keys', $this->connector()->testConnection()->message);

        $this->fake(fn () => ['<html>not found</html>', 404]);
        $this->assertStringContainsString('could not find the WooCommerce API', $this->connector()->testConnection()->message);

        $this->fake(fn () => ['<html>a blog</html>', 200]);
        $this->assertStringContainsString('did not answer like a WooCommerce shop', $this->connector()->testConnection()->message);

        $this->assertStringContainsString('fill in', (new WooCommerceConnector(['url' => 'https://shop.test']))->testConnection()->message);
    }

    public function test_the_store_address_is_checked_before_anything_is_sent(): void
    {
        Http::swap(new Factory());
        Http::fake();

        foreach (['ftp://shop.test', 'not a url', 'https://user:pass@shop.test', 'https://'] as $url) {
            $this->assertFalse($this->connector(url: $url)->testConnection()->ok, $url);
        }

        Http::assertNothingSent();
    }

    public function test_a_shop_without_pretty_permalinks_is_reached_through_rest_route(): void
    {
        $this->sent = [];
        Http::swap(new Factory());
        Http::fake(function (Request $request) {
            $this->sent[] = $request;

            return str_contains($request->url(), 'rest_route=')
                ? Http::response([['id' => 1]], 200)
                : Http::response('<html>404</html>', 404);
        });

        $result = $this->connector('source')->testConnection();

        $this->assertTrue($result->ok);
        $this->assertStringContainsString('/?rest_route=%2Fwc%2Fv3%2Fproducts', $this->sent[1]->url());
        $this->assertStringContainsString('per_page=1', $this->sent[1]->url(), 'query params survive next to rest_route');
    }

    public function test_simple_products_and_variations_are_read_in_the_neutral_shape(): void
    {
        $this->fake(fn ($m, $path) => match ($path) {
            'settings/products/woocommerce_weight_unit' => [['value' => 'g']],
            'products' => [[
                ['id' => 5, 'type' => 'simple', 'name' => 'Mug', 'sku' => 'MUG-1', 'regular_price' => '9.50', 'price' => '8.00', 'weight' => '500',
                    'description' => '<p>Big &amp; nice</p>', 'global_unique_id' => '4006381333931', 'categories' => [['name' => 'Kitchen', 'slug' => 'kitchen'], ['name' => 'Uncategorized', 'slug' => 'uncategorized']]],
                ['id' => 6, 'type' => 'grouped', 'name' => 'Bundle', 'sku' => 'B'],
                ['id' => 7, 'type' => 'variable', 'name' => 'Shirt', 'description' => '', 'categories' => [['name' => 'Uncategorized', 'slug' => 'uncategorized'], ['name' => 'Clothes', 'slug' => 'clothes']], 'variations' => [71, 72]],
            ]],
            'products/7/variations' => [[
                ['id' => 71, 'sku' => 'SH-S', 'regular_price' => '20', 'price' => '', 'weight' => '', 'description' => '', 'attributes' => [['name' => 'Size', 'option' => 'Small'], ['name' => 'Colour', 'option' => 'Red']]],
                ['id' => 72, 'sku' => '', 'regular_price' => '', 'price' => '22', 'weight' => '', 'description' => '', 'attributes' => []],
            ]],
        });

        $rows = $this->connector('source', ['products'])->fetch('products', 10);

        $this->assertCount(3, $rows, 'the grouped product is skipped');
        $this->assertSame([
            'source_ref' => '5', 'sku' => 'MUG-1', 'name' => 'Mug', 'price' => 9.5, 'cost' => null, 'barcode' => '4006381333931',
            'weight' => 0.5, 'description' => 'Big & nice', 'category' => 'Kitchen',
        ], $rows[0], 'grams become kilograms');
        $this->assertSame('Shirt - Small, Red', $rows[1]['name']);
        $this->assertSame('Clothes', $rows[1]['category'], 'a variation takes its parent category');
        $this->assertNull($rows[2]['sku'], 'an empty SKU is null');
        $this->assertSame(22.0, $rows[2]['price'], 'falls back to the current price');

        $this->assertSame('Small, Red', $rows[1]['variant']);
        $this->assertSame('Variation', $rows[2]['variant'], 'a variation with no options still counts as one');
        $this->assertSame(\App\Connectors\Support\Variants::NOTE, $rows[1]['note']);
        $this->assertArrayNotHasKey('note', $rows[0], 'a simple product has no note (the full-array check above also proves it)');
        $this->assertSame(['ref' => 'woo:7', 'title' => 'Shirt', 'size' => 2, 'options' => ['Size' => 'Small', 'Colour' => 'Red']], $rows[1]['group']);
        $this->assertArrayNotHasKey('group', $rows[2], 'a variation with no option values cannot be grouped');
    }

    public function test_only_as_many_pages_as_needed_are_fetched(): void
    {
        $this->fake(fn ($m, $path, $q) => $path === 'products'
            ? [array_map(fn ($i) => ['id' => (int) $q['page'] * 1000 + $i, 'type' => 'simple', 'name' => "P$i", 'sku' => "S$i"], range(1, 100))]
            : [['value' => 'kg']]);

        $rows = $this->connector('source', ['products'])->fetch('products', 5);

        $this->assertCount(5, $rows);
        $pages = array_filter($this->sent, fn ($r) => str_contains($r->url(), '/products?'));
        $this->assertCount(1, $pages, 'one page is enough for five records');
    }

    public function test_every_variation_is_read_when_a_product_has_more_than_a_page_of_them(): void
    {
        $ids = range(1001, 1150);
        $row = fn (int $id) => ['id' => $id, 'sku' => "V-$id", 'regular_price' => '5', 'manage_stock' => true, 'stock_quantity' => 2,
            'attributes' => [['name' => 'Size', 'option' => "S$id"]]];
        $this->fake(function ($m, $path, $q) use ($ids, $row) {
            if ($path === 'products/7/variations') {
                $page = array_slice($ids, ((int) ($q['page'] ?? 1) - 1) * 100, 100);

                return [array_map($row, $page)];
            }
            if ($path === 'products') {
                return [[['id' => 7, 'type' => 'variable', 'name' => 'Big shirt', 'categories' => [], 'variations' => $ids]]];
            }

            return [['value' => 'kg']];
        });

        $products = $this->connector('source')->fetch('products', 200);
        $this->assertCount(150, $products);
        $this->assertSame('V-1001', $products[0]['sku']);
        $this->assertSame('V-1150', $products[149]['sku']);
        $this->assertSame(150, $products[149]['group']['size']);
        $this->assertStringContainsString('page=2', $this->lastWith('GET', 'products/7/variations')->url());

        $this->assertCount(150, $this->connector('source')->fetch('inventory', 200), 'stock of every variation too');
    }

    public function test_count_adds_simple_products_and_variations(): void
    {
        $this->fake(fn ($m, $path, $q) => ($q['type'] ?? '') === 'simple'
            ? [[], 200, ['X-WP-Total' => '12']]
            : [[['id' => 1, 'type' => 'simple'], ['id' => 2, 'type' => 'variable', 'variations' => [1, 2, 3]], ['id' => 3, 'type' => 'variable', 'variations' => [4]]]]);

        $this->assertSame(16, $this->connector('source', ['products'])->count('products'));
    }

    public function test_product_plan_skips_existing_skus_and_ignores_fuzzy_matches(): void
    {
        $this->fake(fn () => [[['id' => 1, 'sku' => 'EXISTS', 'type' => 'simple'], ['id' => 2, 'sku' => 'NEW-2', 'type' => 'simple']]]);

        $plan = $this->connector()->plan('products', [
            ['source_ref' => '1', 'sku' => 'exists', 'name' => 'A'],
            ['source_ref' => '2', 'sku' => 'NEW', 'name' => 'B'],
            ['source_ref' => '3', 'sku' => '', 'name' => 'C'],
        ]);

        $this->assertSame(['skip', 'create', 'fail'], array_column($plan, 'action'));
        parse_str(parse_url($this->sent[0]->url(), PHP_URL_QUERY), $q);
        $this->assertSame('exists,NEW', $q['sku'], 'one lookup for all SKUs');
        parse_str(parse_url($this->lastWith('GET', '/products')->url(), PHP_URL_QUERY), $q);
        $this->assertSame(['trash', 'NEW'], [$q['status'], $q['sku']], 'then only the new one is looked for in the Trash');
        $this->assertCount(2, $this->sent);
    }

    public function test_a_new_product_is_a_draft_with_its_details_in_the_shops_weight_unit(): void
    {
        $this->fake(fn ($m, $path) => match ($path) {
            'settings/products/woocommerce_weight_unit' => [['value' => 'lbs']],
            default => [['id' => 99]],
        });

        $id = $this->connector()->create('products', [
            'name' => 'Mug', 'sku' => 'MUG-1', 'price' => 9.5, 'barcode' => '123', 'weight' => 1.0,
            'description' => "Line 1\n<b>x</b>", 'category' => 'Kitchen',
        ], ['tax_code' => 'reduced-rate']);

        $this->assertSame('99', $id);
        $body = $this->lastWith('POST', '/products')->data();
        $this->assertSame('draft', $body['status'], 'a free test never publishes to a shop');
        $this->assertSame(['Mug', 'simple', 'MUG-1', '9.50', '123'], [$body['name'], $body['type'], $body['sku'], $body['regular_price'], $body['global_unique_id']]);
        $this->assertSame("Line 1<br />\n&lt;b&gt;x&lt;/b&gt;", $body['description'], 'description text is escaped');
        $this->assertSame('2.2046', $body['weight'], '1 kg in pounds');
        $this->assertSame(['taxable', 'reduced-rate'], [$body['tax_status'], $body['tax_class']]);
        $this->assertFalse($body['manage_stock']);
    }

    public function test_the_standard_tax_class_is_sent_as_empty(): void
    {
        $this->fake(fn () => [['id' => 1, 'value' => 'kg']]);

        $this->connector()->create('products', ['name' => 'A', 'sku' => 'A'], ['tax_code' => 'standard']);

        $this->assertSame('', $this->lastWith('POST', '/products')->data()['tax_class']);
    }

    public function test_woocommerce_refusals_become_readable_errors(): void
    {
        $this->fake(fn () => [['code' => 'product_invalid_sku', 'message' => 'Invalid or duplicated SKU.<script>x</script>'], 400]);

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessage('WooCommerce said: Invalid or duplicated SKU.x');
        $this->connector()->create('products', ['name' => 'A', 'sku' => 'A']);
    }

    private function stockShop(array $product): callable
    {
        return fn ($m, $path) => match (true) {
            $m === 'GET' && $path === 'products' => [[$product]],
            $m === 'PUT' => [['id' => $product['id']]],
            default => [[]],
        };
    }

    public function test_stock_plan_decides_create_skip_or_fail_per_line(): void
    {
        $line = fn (float $qty, string $sku = 'A-1') => [['source_ref' => '1', 'sku' => $sku, 'name' => 'Mug', 'quantity' => $qty]];
        $simple = ['id' => 5, 'sku' => 'A-1', 'type' => 'simple', 'manage_stock' => false, 'stock_quantity' => null];

        $this->fake($this->stockShop($simple));
        $this->assertSame('create', $this->connector()->plan('inventory', $line(5))['1']['action']);

        $this->fake($this->stockShop([...$simple, 'manage_stock' => true, 'stock_quantity' => 12]));
        $plan = $this->connector()->plan('inventory', $line(5));
        $this->assertSame('skip', $plan['1']['action']);
        $this->assertStringContainsString('Already has 12', $plan['1']['reason']);

        $this->fake($this->stockShop([...$simple, 'type' => 'variable']));
        $this->assertStringContainsString('variable products', $this->connector()->plan('inventory', $line(5))['1']['reason']);

        $this->fake($this->stockShop($simple));
        $this->assertSame('fail', $this->connector()->plan('inventory', $line(-1))['1']['action']);
        $missing = $this->connector()->plan('inventory', $line(5, 'OTHER'))['1'];
        $this->assertSame('fail', $missing['action']);
        $this->assertTrue($missing['missing_product']);
    }

    public function test_stock_is_set_on_the_product_found_by_sku(): void
    {
        $this->fake($this->stockShop(['id' => 5, 'sku' => 'A-1', 'type' => 'simple', 'manage_stock' => false, 'stock_quantity' => null]));

        $c = $this->connector();
        $c->plan('inventory', [['source_ref' => '1', 'sku' => 'A-1', 'quantity' => 12.6]]);
        $id = $c->create('inventory', ['sku' => 'A-1', 'quantity' => 12.6]);

        $this->assertSame('5', $id);
        $this->assertSame(['manage_stock' => true, 'stock_quantity' => 13], $this->lastWith('PUT', '/products/5')->data());
    }

    private function variant(string $ref, ?string $sku, array $options, float $price = 40.0): array
    {
        return ['source_ref' => $ref, 'sku' => $sku, 'name' => 'Hoodie', 'price' => $price, 'description' => 'Warm.', 'barcode' => '99'.$ref,
            'group' => \App\Connectors\Support\Variants::group('x:1', 'Hoodie', 3, $options)];
    }

    public function test_the_variants_of_a_product_become_one_variable_product_with_its_variations(): void
    {
        $this->fake(fn ($m, $path) => match (true) {
            $path === 'settings/products/woocommerce_weight_unit' => [['value' => 'kg']],
            $path === 'products' => [['id' => 50]],
            $path === 'products/50/variations/batch' => [['create' => [['id' => 501], ['id' => 502], ['error' => ['code' => 'woocommerce_rest_product_sku_unique', 'message' => 'Invalid or duplicated SKU.']]]]],
            default => [[]],
        });

        $out = $this->connector()->createGroup([
            $this->variant('a', 'H-S', ['Size' => 'S']),
            $this->variant('b', 'H-M', ['Size' => 'M'], 42.0),
            $this->variant('c', 'H-L', ['Size' => 'L']),
        ], ['tax_code' => 'standard']);

        $parentRequest = array_values(array_filter($this->sent, fn ($r) => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/wc/v3/products')));
        $this->assertCount(1, $parentRequest, 'one parent product');
        $parent = $parentRequest[0]->data();
        $this->assertSame(['Hoodie', 'variable', 'draft'], [$parent['name'], $parent['type'], $parent['status']], 'a draft: a free test never publishes');
        $this->assertSame([['name' => 'Size', 'visible' => true, 'variation' => true, 'options' => ['S', 'M', 'L']]], $parent['attributes']);
        $this->assertSame(['taxable', ''], [$parent['tax_status'], $parent['tax_class']]);

        $items = $this->lastWith('POST', '/products/50/variations/batch')->data()['create'];
        $this->assertSame(['H-S', 'H-M', 'H-L'], array_column($items, 'sku'));
        $this->assertSame(['40.00', '42.00', '40.00'], array_column($items, 'regular_price'));
        $this->assertSame([['name' => 'Size', 'option' => 'M']], $items[1]['attributes']);

        $this->assertSame('501', $out['a']);
        $this->assertSame('502', $out['b']);
        $this->assertInstanceOf(ConnectorException::class, $out['c'], 'a refused variation fails alone');
        $this->assertSame('WooCommerce said: Invalid or duplicated SKU.', $out['c']->getMessage());
    }

    public function test_variants_that_cannot_share_a_product_say_why(): void
    {
        $c = $this->connector();

        $this->assertNull($c->groupingProblem([$this->variant('a', 'A', ['Size' => 'S']), $this->variant('b', 'B', ['Size' => 'M'])]));
        $this->assertStringContainsString('same options', $c->groupingProblem([$this->variant('a', 'A', ['Size' => 'S']), $this->variant('b', 'B', ['Colour' => 'Red'])]));
        $this->assertStringContainsString('same option values', $c->groupingProblem([$this->variant('a', 'A', ['Size' => 'S']), $this->variant('b', 'B', ['Size' => 'S'])]));
    }

    public function test_stock_for_a_variation_is_set_through_its_parent(): void
    {
        $this->fake(fn ($m, $path) => match (true) {
            $m === 'GET' && $path === 'products' => [[['id' => 501, 'sku' => 'H-S', 'type' => 'variation', 'parent_id' => 50, 'manage_stock' => false, 'stock_quantity' => null]]],
            $m === 'PUT' => [['id' => 501]],
            default => [[]],
        });

        $c = $this->connector();
        $this->assertSame('create', $c->plan('inventory', [['source_ref' => '1', 'sku' => 'H-S', 'quantity' => 4]])['1']['action'], 'a variation is accepted');
        $this->assertSame('501', $c->create('inventory', ['sku' => 'H-S', 'quantity' => 4]));
        $this->assertSame(['manage_stock' => true, 'stock_quantity' => 4], $this->lastWith('PUT', '/products/50/variations/501')->data());
    }

    public function test_stock_for_a_variation_created_a_moment_ago_needs_no_lookup(): void
    {
        $this->fake(fn ($m, $path) => match (true) {
            $path === 'settings/products/woocommerce_weight_unit' => [['value' => 'kg']],
            $path === 'products' => [['id' => 50]],
            $path === 'products/50/variations/batch' => [['create' => [['id' => 501], ['id' => 502]]]],
            $m === 'PUT' => [['id' => 502]],
            default => [[]],
        });

        $c = $this->connector();
        $c->createGroup([$this->variant('a', 'H-S', ['Size' => 'S']), $this->variant('b', 'H-M', ['Size' => 'M'])]);
        $sent = count($this->sent);
        $c->create('inventory', ['sku' => 'H-M', 'quantity' => 3]);

        $this->assertCount($sent + 1, $this->sent, 'only the stock write, no search by SKU');
        $this->lastWith('PUT', '/products/50/variations/502');
    }

    public function test_stock_is_read_for_products_and_variations_that_manage_their_own(): void
    {
        $this->fake(fn ($m, $path) => match ($path) {
            'settings/products/woocommerce_weight_unit' => [['value' => 'kg']],
            'products' => [[
                ['id' => 5, 'type' => 'simple', 'name' => 'Mug', 'sku' => 'MUG-1', 'manage_stock' => true, 'stock_quantity' => 12],
                ['id' => 6, 'type' => 'simple', 'name' => 'Poster', 'sku' => 'POS-1', 'manage_stock' => false, 'stock_quantity' => null],
                ['id' => 7, 'type' => 'variable', 'name' => 'Shirt', 'categories' => [], 'variations' => [71, 72, 73]],
            ]],
            'products/7/variations' => [[
                ['id' => 71, 'sku' => 'SH-S', 'manage_stock' => true, 'stock_quantity' => 4, 'attributes' => [['name' => 'Size', 'option' => 'Small']]],
                ['id' => 72, 'sku' => 'SH-M', 'manage_stock' => 'parent', 'stock_quantity' => null, 'attributes' => [['name' => 'Size', 'option' => 'Medium']]],
                ['id' => 73, 'sku' => 'SH-L', 'manage_stock' => true, 'stock_quantity' => 0, 'attributes' => [['name' => 'Size', 'option' => 'Large']]],
            ]],
        });

        $c = $this->connector('source', ['inventory']);
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $c->readableEntities());

        $rows = $c->fetch('inventory', 10);

        $this->assertSame(['MUG-1', 'SH-S', 'SH-L'], array_column($rows, 'sku'), 'unmanaged stock and shared parent stock have no count of their own');
        $this->assertSame([12.0, 4.0, 0.0], array_column($rows, 'quantity'));
        $this->assertSame('Shirt - Small', $rows[1]['name']);
        $this->assertSame(['SH-S'], array_column($c->fetch('inventory', 1, 1), 'sku'), 'paging works on the lines that exist');
    }

    public function test_shipments_are_completed_orders_with_tracking_when_the_shop_has_it(): void
    {
        $this->fake(fn ($m, $path, $q) => match (true) {
            $path === 'orders' && ($q['per_page'] ?? 0) == 1 => [[], 200, ['X-WP-Total' => '2']],
            $path === 'orders' => [[
                ['id' => 40, 'number' => '40', 'date_completed_gmt' => '2026-11-20T10:00:00', 'meta_data' => [
                    ['key' => '_wc_shipment_tracking_items', 'value' => [['tracking_provider' => 'ups', 'custom_tracking_provider' => '', 'tracking_number' => '1Z999', 'date_shipped' => '1763632800']]],
                ]],
                ['id' => 41, 'number' => '41', 'date_completed_gmt' => '2026-11-21T08:00:00', 'meta_data' => [['key' => '_sync_wizard_ref', 'value' => 'S00007']]],
            ]],
        });

        $c = $this->connector('source', ['fulfilment']);
        $this->assertSame(2, $c->count('fulfilment'));

        $rows = $c->fetch('fulfilment', 10);

        $this->assertSame('completed', $this->queryOf($this->lastWith('GET', '/orders'))['status'], 'only completed orders');
        $this->assertSame(['40', 'S00007'], array_column($rows, 'order_reference'), 'an imported order is known by the number it arrived with');
        $this->assertSame(['1Z999', null], array_column($rows, 'tracking'));
        $this->assertSame(['ups', null], array_column($rows, 'carrier'));
        $this->assertSame('2025-11-20T10:00:00Z', $rows[0]['date'], 'the date the tracking says it shipped');
        $this->assertSame('2026-11-21T08:00:00Z', $rows[1]['date'], 'otherwise the date the order was completed');
    }

    private function queryOf(\Illuminate\Http\Client\Request $r): array
    {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return $q;
    }

    public function test_tax_classes_become_the_choices_and_only_products_need_mapping(): void
    {
        $this->fake(fn () => [[['slug' => 'standard', 'name' => 'Standard rate'], ['slug' => 'zero-rate', 'name' => 'Zero rate']]]);

        $this->assertSame(['standard' => 'Standard rate', 'zero-rate' => 'Zero rate'], $this->connector()->lookups()['tax_codes']);
        $this->assertSame('tax_code', $this->connector()->mappingFields(['products', 'inventory'])[0]['key']);
        $this->assertSame([], $this->connector()->mappingFields(['inventory']));

        $this->fake(fn () => [['code' => 'woocommerce_rest_cannot_view'], 401]);
        $this->assertSame([], $this->connector()->lookups()['tax_codes'], 'no access to tax settings just hides the choice');
    }

    public function test_plain_http_shops_use_query_string_auth_in_local_development_only(): void
    {
        $this->fake(fn () => [[]]);

        $this->connector('source', url: 'http://localhost/shop')->testConnection();
        $url = $this->lastWith('GET', '/wp-json/wc/v3/products')->url();
        $this->assertStringStartsWith('http://localhost/shop/wp-json', $url, 'a subdirectory install keeps its path');
        $this->assertStringContainsString('consumer_key=ck_1', $url);

        $this->app['env'] = 'production';
        $this->assertFalse($this->connector('source', url: 'http://shop.test')->testConnection()->ok, 'plain http is refused outside local development');
    }


    private function wooOrder(array $over = []): array
    {
        return $over + [
            'id' => 22, 'number' => '22', 'status' => 'processing', 'currency' => 'INR', 'total' => '45201.00',
            'date_created_gmt' => '2026-11-10T09:00:00', 'billing' => ['first_name' => 'Test', 'last_name' => 'Buyer', 'email' => 'test.buyer@example.test'],
            'line_items' => [
                ['sku' => 'AC-001', 'name' => 'Air conditioner', 'quantity' => 1, 'price' => 45000],
                ['sku' => '', 'name' => 'Gift wrapping', 'quantity' => 2, 'price' => 100.5],
            ],
            'meta_data' => [],
        ];
    }

    public function test_orders_are_counted_and_read_in_the_neutral_shape(): void
    {
        $this->fake(fn ($m, $path, $q) => ($q['per_page'] ?? '') === '1'
            ? [[$this->wooOrder()], 200, ['X-WP-Total' => '7']]
            : [[$this->wooOrder(), $this->wooOrder(['id' => 23, 'number' => '23', 'meta_data' => [['key' => '_sync_wizard_ref', 'value' => 'S00009']]])]]);

        $c = $this->connector('source', ['orders']);
        $this->assertSame(7, $c->count('orders'));

        $rows = $c->fetch('orders', 10);
        $this->assertSame([
            'source_ref' => '22', 'reference' => '22', 'date' => '2026-11-10T09:00:00Z', 'state' => 'processing', 'currency' => 'INR', 'total' => 45201.0,
            'customer' => ['name' => 'Test Buyer', 'email' => 'test.buyer@example.test'],
            'lines' => [
                ['sku' => 'AC-001', 'name' => 'Air conditioner', 'quantity' => 1.0, 'price' => 45000.0],
                ['sku' => null, 'name' => 'Gift wrapping', 'quantity' => 2.0, 'price' => 100.5],
            ],
        ], $rows[0]);
        $this->assertSame('S00009', $rows[1]['reference'], 'an imported order keeps the number it had before');
    }

    public function test_an_order_is_created_as_pending_with_its_number_in_meta_and_a_private_note(): void
    {
        $this->fake(fn ($m, $path, $q) => match (true) {
            $m === 'GET' && $path === 'products' => [[['id' => 17, 'sku' => 'AC-001', 'type' => 'simple']]],
            $m === 'POST' && $path === 'orders' => [['id' => 31]],
            default => [['id' => 1]],
        });

        $id = $this->connector()->create('orders', [
            'reference' => 'S00001', 'date' => '2026-11-18 09:30:00', 'currency' => 'inr', 'total' => 45201,
            'customer' => ['name' => 'Test Buyer', 'email' => 'test.buyer@example.test'],
            'lines' => [['sku' => 'AC-001', 'name' => 'Air conditioner', 'quantity' => 1, 'price' => 45000], ['sku' => null, 'name' => 'Gift wrapping', 'quantity' => 2.0, 'price' => 100.5]],
        ]);

        $this->assertSame('31', $id);
        $body = collect($this->sent)->first(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/wc/v3/orders'))->data();
        $this->assertSame('pending', $body['status'], 'pending sends no customer email');
        $this->assertFalse($body['set_paid']);
        $this->assertSame('INR', $body['currency']);
        $this->assertSame(['first_name' => 'Test', 'last_name' => 'Buyer', 'email' => 'test.buyer@example.test'], $body['billing']);
        $this->assertSame([['key' => '_sync_wizard_ref', 'value' => 'S00001']], $body['meta_data']);
        $this->assertSame(['quantity' => 1, 'subtotal' => '45000.00', 'total' => '45000.00', 'product_id' => 17], $body['line_items'][0], 'linked to the shop product by SKU');
        $this->assertSame(['quantity' => 2, 'subtotal' => '201.00', 'total' => '201.00', 'name' => 'Gift wrapping', 'sku' => 'sync-wizard-line'], $body['line_items'][1], 'WooCommerce needs a SKU even on a free-text line');

        $note = $this->lastWith('POST', '/orders/31/notes')->data();
        $this->assertFalse($note['customer_note'], 'the import note is private');
        $this->assertStringContainsString('Original date: 2026-11-18 09:30 UTC', $note['note']);
    }

    public function test_a_failed_note_does_not_fail_the_order(): void
    {
        $this->fake(fn ($m, $path) => match (true) {
            $path === 'orders' && $m === 'POST' => [['id' => 31]],
            str_ends_with($path, '/notes') => [['code' => 'x', 'message' => 'no'], 500],
            default => [[]],
        });

        $id = $this->connector()->create('orders', ['reference' => 'S1', 'lines' => [['sku' => 'Z', 'name' => 'Z', 'quantity' => 1, 'price' => 1]]]);

        $this->assertSame('31', $id);
    }

    public function test_imported_orders_are_found_by_the_number_in_their_meta(): void
    {
        $this->fake(fn () => [[
            $this->wooOrder(['id' => 40, 'meta_data' => [['key' => '_sync_wizard_ref', 'value' => 'S00001']]]),
            $this->wooOrder(['id' => 41, 'meta_data' => [['key' => 'other', 'value' => 'S00002']]]),
        ]]);

        $line = [['sku' => 'A', 'name' => 'Mug', 'quantity' => 1, 'price' => 5]];
        $plan = $this->connector()->plan('orders', [
            ['source_ref' => '1', 'reference' => 'S00001', 'lines' => $line],
            ['source_ref' => '2', 'reference' => 'S00002', 'lines' => $line],
        ]);

        $this->assertSame(['skip', 'create'], array_column($plan, 'action'), 'only the wizard meta counts');
    }


    public function test_shipments_skip_orders_already_shipped_or_completed_and_flag_missing_orders(): void
    {
        $this->fake(fn () => [[
            $this->wooOrder(['id' => 40, 'number' => '40', 'status' => 'processing', 'meta_data' => [['key' => '_sync_wizard_ref', 'value' => 'S00001']]]),
            $this->wooOrder(['id' => 41, 'number' => '41', 'status' => 'completed']),
            $this->wooOrder(['id' => 42, 'number' => '42', 'status' => 'processing', 'meta_data' => [['key' => '_sync_wizard_shipment', 'value' => 'Shipped.']]]),
        ]]);

        $plan = $this->connector()->plan('fulfilment', [
            ['source_ref' => '1', 'order_reference' => 'S00001'],   // found by the number it came with
            ['source_ref' => '2', 'order_reference' => '41'],        // completed in the shop
            ['source_ref' => '3', 'order_reference' => '42'],        // already carries a wizard shipment
            ['source_ref' => '4', 'order_reference' => '999'],       // not there
        ]);

        $this->assertSame(['create', 'skip', 'skip', 'fail'], array_column($plan, 'action'));
        $this->assertTrue($plan['4']['missing_order']);
    }

    public function test_a_shipment_is_a_private_note_and_order_meta_and_never_changes_the_status(): void
    {
        $this->fake(fn ($m, $path) => match (true) {
            $m === 'GET' && $path === 'orders' => [[$this->wooOrder(['id' => 40, 'number' => '40', 'meta_data' => [['key' => '_sync_wizard_ref', 'value' => 'S00001']]])]],
            default => [['id' => 7]],
        });

        $c = $this->connector();
        $c->plan('fulfilment', [['source_ref' => '1', 'order_reference' => 'S00001']]);
        $id = $c->create('fulfilment', ['order_reference' => 'S00001', 'tracking' => 'JD0146', 'carrier' => 'DHL', 'date' => '2026-11-20 10:00:00']);

        $this->assertSame('40', $id);
        $note = $this->lastWith('POST', '/orders/40/notes')->data();
        $this->assertFalse($note['customer_note'], 'a private note, not shown to the customer');
        $this->assertSame('Shipped on 2026-11-20 with DHL. Tracking number: JD0146. Moved by Free Sync Wizard.', $note['note']);

        $put = $this->lastWith('PUT', '/orders/40')->data();
        $this->assertArrayNotHasKey('status', $put, 'completing an order would email the customer');
        $this->assertSame('_sync_wizard_shipment', $put['meta_data'][0]['key']);
    }
}
