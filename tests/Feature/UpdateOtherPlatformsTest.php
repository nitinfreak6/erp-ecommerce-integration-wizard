<?php

namespace Tests\Feature;

use App\Connectors\Brightpearl\BrightpearlConnector;
use App\Connectors\Cin7\Cin7Connector;
use App\Connectors\ConnectorException;
use App\Connectors\Contracts\SuppliesProductUpdates;
use App\Connectors\Contracts\UpdatesProducts;
use App\Connectors\Support\Variants;
use App\Connectors\WooCommerce\WooCommerceConnector;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeOdoo;
use Tests\TestCase;

/** Updating existing products on WooCommerce, Cin7 Core, Odoo and Brightpearl. Shopify is in UpdateExistingTest. */
class UpdateOtherPlatformsTest extends TestCase
{
    /** @var list<array{method:string,path:string,body:array<mixed>}> every request that changes something */
    private array $writes = [];

    private function record(array $with = []): array
    {
        return $with + ['source_ref' => '1', 'sku' => 'MUG', 'name' => 'Mug & Co', 'price' => 250.0, 'barcode' => '111', 'weight' => 0.4, 'description' => "A mug.\nHolds tea."];
    }

    private function variantRecord(string $ref, string $sku, string $size, string $title = 'Tee', int $of = 2): array
    {
        return $this->record(['source_ref' => $ref, 'sku' => $sku, 'name' => "$title - $size", 'price' => 300.0, 'description' => null,
            'group' => Variants::group('x:'.$title, $title, $of, ['Size' => $size])]);
    }

    private function planFor(UpdatesProducts $target, array $records): array
    {
        return $target->planUpdates($records, array_fill_keys(array_column($records, 'source_ref'), ['action' => 'skip', 'reason' => 'x', 'exists' => true]));
    }

    /** @param callable(string,string,array<string,mixed>):mixed $answer gets method, path and query */
    private function fake(string $base, callable $answer): void
    {
        $this->writes = [];
        Http::swap(new Factory());
        Http::fake(function (Request $request) use ($base, $answer) {
            $parts = parse_url($request->url());
            parse_str($parts['query'] ?? '', $query);
            $path = ltrim(substr($parts['path'], strlen($base)), '/');
            if ($request->method() !== 'GET') {
                $this->writes[] = ['method' => $request->method(), 'path' => $path, 'body' => $request->data()];
            }

            return Http::response($answer($request->method(), $path, $query), 200);
        });
    }

    public function test_every_platform_can_both_feed_updates_and_make_them_and_says_what_it_changes(): void
    {
        foreach (config('connectors.platforms') as $slug => $platform) {
            $class = $platform['connector'];
            $this->assertTrue(is_subclass_of($class, SuppliesProductUpdates::class) && is_subclass_of($class, UpdatesProducts::class), $slug);
            $terms = (new $class([]))->updateTerms();
            $this->assertNotSame('', $terms['changes'], $slug);
            $this->assertStringContainsStringIgnoringCase('stock', $terms['kept'], $slug);
        }
    }

    // ── WooCommerce ──────────────────────────────────────────────────────

    /** @param array<string,mixed> $rows what a SKU search finds @param array<int,array<string,mixed>> $parents */
    private function woo(array $rows, array $parents = []): WooCommerceConnector
    {
        $this->fake('/wp-json/wc/v3', function (string $method, string $path) use ($rows, $parents) {
            if ($method !== 'GET') {
                return ['id' => 1];
            }
            if (str_starts_with($path, 'settings/')) {
                return ['value' => 'g'];
            }

            return preg_match('#^products/(\d+)$#', $path, $m) ? $parents[(int) $m[1]] : $rows;
        });

        return new WooCommerceConnector(['url' => 'https://shop.test', 'consumer_key' => 'ck_1', 'consumer_secret' => 'cs_1'], ['role' => 'target', 'entities' => ['products']]);
    }

    private function wooMug(array $with = []): array
    {
        // As WooCommerce hands back what createProduct() sent.
        return $with + ['id' => 7, 'sku' => 'MUG', 'type' => 'simple', 'name' => 'Mug &amp; Co', 'regular_price' => '250.00', 'sale_price' => '200.00',
            'description' => "<p>A mug.<br />\nHolds tea.</p>\n", 'global_unique_id' => '111', 'weight' => '400', 'status' => 'publish'];
    }

    public function test_woocommerce_leaves_a_product_it_created_alone(): void
    {
        $plan = $this->planFor($this->woo([$this->wooMug()]), [$this->record()]);

        $this->assertSame(['action' => 'skip', 'reason' => 'A product with this SKU already exists, and there is nothing to change.'], $plan['1']);
    }

    public function test_woocommerce_sends_only_what_differs_and_never_status_stock_or_sale_price(): void
    {
        $woo = $this->woo([$this->wooMug()]);
        $decision = $this->planFor($woo, [$this->record(['name' => 'Big Mug', 'price' => 300.0, 'weight' => 0.5, 'barcode' => '222', 'description' => 'Bigger.'])])['1'];

        $this->assertSame(['Name', 'Description', 'Price', 'Barcode', 'Weight'], array_column($decision['changes'], 'label'));
        $this->assertSame('7', $woo->update($decision));
        $this->assertSame([['method' => 'PUT', 'path' => 'products/7',
            'body' => ['name' => 'Big Mug', 'description' => 'Bigger.', 'regular_price' => '300.00', 'global_unique_id' => '222', 'weight' => '500']]], $this->writes);
    }

    public function test_empty_values_change_nothing_on_woocommerce(): void
    {
        $empty = $this->record(['price' => null, 'barcode' => '', 'weight' => null, 'description' => null]);

        $this->assertSame('skip', $this->planFor($this->woo([$this->wooMug()]), [$empty])['1']['action']);
    }

    public function test_woocommerce_variations_change_their_parent_once_and_only_when_it_is_all_theirs(): void
    {
        $rows = [
            $this->wooMug(['id' => 11, 'sku' => 'TEE-S', 'type' => 'variation', 'parent_id' => 5, 'name' => 'Old Tee - S', 'description' => '']),
            $this->wooMug(['id' => 12, 'sku' => 'TEE-L', 'type' => 'variation', 'parent_id' => 5, 'name' => 'Old Tee - L', 'description' => '']),
        ];
        $parent = [5 => ['id' => 5, 'type' => 'variable', 'name' => 'Old Tee', 'description' => '', 'variations' => [11, 12]]];
        $woo = $this->woo($rows, $parent);

        $plan = $this->planFor($woo, [$this->variantRecord('1', 'TEE-S', 'S'), $this->variantRecord('2', 'TEE-L', 'L')]);
        $this->assertSame([['Name', 'Price'], ['Price']], [array_column($plan['1']['changes'], 'label'), array_column($plan['2']['changes'], 'label')]);

        $woo->update($plan['1']);
        $this->assertSame(['products/5', 'products/5/variations/11'], array_column($this->writes, 'path'));
        $this->assertSame([['name' => 'Tee'], ['regular_price' => '300.00']], array_column($this->writes, 'body'));

        $mixed = $this->planFor($this->woo($rows, $parent), [$this->variantRecord('1', 'TEE-S', 'S'), $this->variantRecord('2', 'TEE-L', 'L', 'Other')]);
        $this->assertSame([['Price'], ['Price']], [array_column($mixed['1']['changes'], 'label'), array_column($mixed['2']['changes'], 'label')]);
        $this->assertStringContainsString('in WooCommerce this SKU is one option of a product with other options', $mixed['1']['reason']);
    }

    public function test_a_product_left_with_one_option_keeps_its_own_name(): void
    {
        $rows = [$this->wooMug(['id' => 11, 'sku' => 'TEE-S', 'type' => 'variation', 'parent_id' => 5, 'regular_price' => '300.00', 'description' => ''])];
        $parent = [5 => ['id' => 5, 'type' => 'variable', 'name' => 'Tee', 'description' => '', 'variations' => [11]]];

        $plan = $this->planFor($this->woo($rows, $parent), [$this->variantRecord('1', 'TEE-S', 'S')]);

        $this->assertSame('skip', $plan['1']['action'], 'not renamed to "Tee - S"');
    }

    public function test_two_woocommerce_products_with_one_sku_are_both_left_alone(): void
    {
        $plan = $this->planFor($this->woo([$this->wooMug(), $this->wooMug(['id' => 8])]), [$this->record(['price' => 1.0])]);

        $this->assertSame(['skip', true], [$plan['1']['action'], $plan['1']['warn']]);
        $this->assertStringContainsString('more than one product in WooCommerce', $plan['1']['reason']);
    }

    // ── Cin7 Core ────────────────────────────────────────────────────────

    private function cin7(array $products): Cin7Connector
    {
        $this->fake('/ExternalApi/v2', fn (string $method) => $method === 'GET' ? ['Total' => count($products), 'Products' => $products] : ['ID' => 'p-1']);

        return new Cin7Connector(['account_id' => '11111111-2222-3333-4444-555555555555', 'application_key' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee']);
    }

    private function cin7Mug(array $with = []): array
    {
        return $with + ['ID' => 'p-1', 'SKU' => 'MUG', 'Name' => 'Mug & Co', 'PriceTier1' => 250.0, 'PriceTier2' => 99.0, 'Barcode' => '111',
            'Weight' => 400.0, 'WeightUnits' => 'g', 'Description' => "A mug.\r\nHolds tea.", 'Category' => 'Kitchen', 'AverageCost' => 5.0];
    }

    public function test_cin7_leaves_a_matching_product_alone_and_sends_only_changed_fields(): void
    {
        $this->assertSame('skip', $this->planFor($this->cin7([$this->cin7Mug()]), [$this->record()])['1']['action']);

        $cin7 = $this->cin7([$this->cin7Mug()]);
        $decision = $this->planFor($cin7, [$this->record(['price' => 260.0, 'weight' => 0.5, 'category' => 'Other', 'cost' => 9.0])])['1'];
        $this->assertSame(['Price', 'Weight'], array_column($decision['changes'], 'label'));

        $cin7->update($decision);
        $this->assertSame([['method' => 'PUT', 'path' => 'product', 'body' => ['ID' => 'p-1', 'PriceTier1' => 260.0, 'Weight' => 500.0]]], $this->writes);
    }

    public function test_cin7_descriptions_read_from_formatted_text_keep_their_line_breaks(): void
    {
        $cin7 = $this->cin7([$this->cin7Mug(['Description' => '<p>A mug.</p><p>Holds tea.</p>'])]);

        $this->assertSame("A mug.\nHolds tea.", $cin7->fetch('products', 5)[0]['description'], 'paragraphs are not glued together');
    }

    // ── Odoo ─────────────────────────────────────────────────────────────

    private function odooData(int $variants = 1, array $variant = [], array $template = []): array
    {
        return [
            'product.product' => [$variant + ['id' => 21, 'default_code' => 'MUG', 'lst_price' => 250.0, 'barcode' => '111', 'weight' => 0.4, 'product_tmpl_id' => [9, 'Mug & Co']]],
            'product.template' => [$template + ['id' => 9, 'name' => 'Mug & Co', 'description_sale' => "A mug.\nHolds tea.", 'product_variant_count' => $variants]],
        ];
    }

    public function test_odoo_leaves_a_matching_product_alone(): void
    {
        $odoo = FakeOdoo::connector($this->odooData(), $fake);
        $fake->fields = [];

        $this->assertSame('skip', $this->planFor($odoo, [$this->record()])['1']['action']);
        $this->assertSame([], $fake->executedWith('write'));
    }

    public function test_odoo_writes_the_price_on_the_product_and_barcode_and_weight_on_the_variant(): void
    {
        $odoo = FakeOdoo::connector($this->odooData(1, ['barcode' => false], ['description_sale' => false]), $fake);
        $fake->fields = [];
        $decision = $this->planFor($odoo, [$this->record(['price' => 275.0, 'weight' => 0.6, 'cost' => 1.0])])['1'];

        $this->assertSame(['Description', 'Price', 'Barcode', 'Weight'], array_column($decision['changes'], 'label'));
        $this->assertSame('9', $odoo->update($decision));
        $writes = array_map(fn ($e) => [$e['model'], $e['args']], $fake->executedWith('write'));
        $this->assertSame([
            ['product.template', [[9], ['description_sale' => "A mug.\nHolds tea.", 'list_price' => 275.0]]],
            ['product.product', [[21], ['barcode' => '111', 'weight' => 0.6]]],
        ], $writes);
    }

    public function test_odoo_never_changes_the_price_of_one_variant_among_several_and_says_so(): void
    {
        $odoo = FakeOdoo::connector($this->odooData(3, [], ['name' => 'All Mugs']), $fake);
        $fake->fields = [];

        $decision = $this->planFor($odoo, [$this->record(['price' => 275.0])])['1'];

        $this->assertSame('skip', $decision['action']);
        $this->assertStringContainsString('The price was left as it is (250.00, not 275.00)', $decision['reason']);
    }

    public function test_odoo_weights_in_pounds_are_compared_and_written_in_pounds(): void
    {
        $odoo = FakeOdoo::connector($this->odooData(1, ['weight' => 2.0, 'weight_uom_name' => 'lb']), $fake);
        $fake->fields = ['product.product' => ['weight_uom_name']];
        $this->assertSame('skip', $this->planFor($odoo, [$this->record(['weight' => 0.9072])])['1']['action']);

        $decision = $this->planFor($odoo, [$this->record(['weight' => 0.4535924])])['1'];
        $this->assertSame(1.0, $decision['apply']['variant']['weight']);
    }

    // ── Brightpearl ──────────────────────────────────────────────────────

    private function brightpearl(array $quantityPrice): BrightpearlConnector
    {
        $this->fake('/public-api/acme', function (string $method, string $path) use ($quantityPrice) {
            return match (true) {
                $method !== 'GET' => ['response' => []],
                $path === 'product-service/price-list/' => ['response' => [['id' => 1, 'priceListTypeCode' => 'SELL'], ['id' => 2, 'priceListTypeCode' => 'BUY']]],
                $path === 'product-service/product-search' => ['response' => ['results' => [[101, 'MUG', 'Mug']],
                    'metaData' => ['columns' => [['name' => 'productId'], ['name' => 'SKU'], ['name' => 'productName']], 'morePagesAvailable' => false]]],
                default => ['response' => [['productId' => 101, 'quantityPrice' => $quantityPrice]]],
            };
        });

        return new BrightpearlConnector(['api_domain' => 'ws-eu1.brightpearl.com', 'account_code' => 'acme', 'app_ref' => 'app-ref-123', 'account_token' => 'tok/en+123=']);
    }

    public function test_brightpearl_changes_only_the_single_unit_selling_price_and_keeps_the_other_breaks(): void
    {
        $this->assertSame('skip', $this->planFor($this->brightpearl(['1' => '250.0000']), [$this->record(['name' => 'Something else'])])['1']['action']);

        $bp = $this->brightpearl(['1' => '250.0000', '10' => '200.0000']);
        $decision = $this->planFor($bp, [$this->record(['price' => 275.0, 'name' => 'New name', 'barcode' => '999'])])['1'];
        $this->assertSame([['label' => 'Price', 'from' => '250.00', 'to' => '275.00']], $decision['changes']);

        $bp->update($decision);
        $this->assertSame([['method' => 'PUT', 'path' => 'product-service/product-price/101/price-list',
            'body' => ['priceLists' => [['sku' => 'MUG', 'priceListId' => 1, 'quantityPrice' => [1 => '275.0000', 10 => '200.0000']]]]]], $this->writes);
    }

    // ── Differences that are only how a platform stores things ───────────

    public function test_a_weight_that_is_only_rounded_and_a_barcode_with_its_letters_trimmed_are_not_changes(): void
    {
        // Found on the real test accounts: Odoo keeps two decimals, WooCommerce only a barcode's digits.
        $pairs = [[0.227, 0.23], [0.23, 0.227], [0.136, 0.14]];
        foreach ($pairs as [$source, $held]) {
            $odoo = FakeOdoo::connector($this->odooData(1, ['weight' => $held]), $fake);
            $fake->fields = [];
            $this->assertSame('skip', $this->planFor($odoo, [$this->record(['weight' => $source])])['1']['action'], "$source against $held");
        }
        foreach ([['5901125', '5901125A'], ['5901125A', '5901125']] as [$source, $held]) {
            $odoo = FakeOdoo::connector($this->odooData(1, ['barcode' => $held]), $fake);
            $fake->fields = [];
            $this->assertSame('skip', $this->planFor($odoo, [$this->record(['barcode' => $source])])['1']['action'], "$source against $held");
        }

        // Real differences are still changes.
        $odoo = FakeOdoo::connector($this->odooData(1, ['weight' => 0.23, 'barcode' => '5901125A']), $fake);
        $fake->fields = [];
        $this->assertSame(['Barcode', 'Weight'], array_column($this->planFor($odoo, [$this->record(['weight' => 0.25, 'barcode' => '5901125B'])])['1']['changes'], 'label'));
        $odoo = FakeOdoo::connector($this->odooData(1, ['weight' => 0.0]), $fake);
        $fake->fields = [];
        $this->assertSame(['Weight'], array_column($this->planFor($odoo, [$this->record(['weight' => 0.004])])['1']['changes'], 'label'), 'a small weight still fills an empty one');
    }

    public function test_a_platform_refusal_is_a_readable_error(): void
    {
        $woo = $this->woo([$this->wooMug()]);
        $decision = $this->planFor($woo, [$this->record(['price' => 1.0])])['1'];
        Http::swap(new Factory());
        Http::fake(['*' => Http::response(['code' => 'woocommerce_rest_error', 'message' => 'Invalid price.'], 400)]);

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessage('WooCommerce said: Invalid price.');
        $woo->update($decision);
    }
}
