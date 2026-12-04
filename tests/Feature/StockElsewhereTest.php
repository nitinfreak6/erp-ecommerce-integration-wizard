<?php

namespace Tests\Feature;

use App\Connectors\Brightpearl\BrightpearlConnector;
use App\Connectors\Cin7\Cin7Connector;
use App\Connectors\Shopify\ShopifyConnector;
use App\Connectors\Support\StockElsewhere;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncRun;
use App\Models\SyncSession;
use App\Models\User;
use App\Services\SyncEngine;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeConnector;
use Tests\Support\FakeOdoo;
use Tests\TestCase;

/** Stock is never added at one location while the product already has stock at another: that counts it twice. */
class StockElsewhereTest extends TestCase
{
    use RefreshDatabase;

    private const HERE = 'gid://shopify/Location/1';

    private const THERE = 'gid://shopify/Location/2';

    private function line(string $ref = '1', string $sku = 'MUG'): array
    {
        return ['source_ref' => $ref, 'sku' => $sku, 'name' => 'Mug', 'quantity' => 7.0];
    }

    public function test_the_warning_names_the_places_with_the_most_stock_first(): void
    {
        $decision = StockElsewhere::skip(['A' => 2, 'B' => 499, 'C' => 1.5, 'D' => 1, 'E' => 1]);

        $this->assertSame(['skip', true], [$decision['action'], $decision['warn']]);
        $this->assertSame('Stock not copied: this product already has stock at another location (B: 499, A: 2, C: 1.5 and 2 more). Adding it here too would count it twice.', $decision['reason']);
    }

    // ── Shopify ──────────────────────────────────────────────────────────

    /**
     * @param  array<string,list<array{0:string,1:string,2:int,3:int}>>  $levels  item id => [location id, name, available, on hand]
     * @param  array<string,list<array{0:string,1:string,2:int,3:int}>>  $secondPage
     */
    private function shopify(array $levels, ?int $availableHere = null, array $secondPage = []): ShopifyConnector
    {
        $shape = fn (array $rows, bool $more) => ['pageInfo' => ['hasNextPage' => $more, 'endCursor' => $more ? 'next' : null], 'nodes' => array_map(fn ($l) => [
            'location' => ['id' => $l[0], 'name' => $l[1]], 'quantities' => [['name' => 'available', 'quantity' => $l[2]], ['name' => 'on_hand', 'quantity' => $l[3]]],
        ], $rows)];

        Http::swap(new Factory());
        Http::fake(function (Request $request) use ($levels, $availableHere, $secondPage, $shape) {
            $query = (string) ($request->data()['query'] ?? '');
            $vars = (array) ($request->data()['variables'] ?? []);
            if (str_contains($query, 'productVariants')) {
                $nodes = array_map(fn ($sku, $n) => ['sku' => $sku, 'inventoryItem' => ['id' => "item-$n", 'tracked' => true,
                    'inventoryLevel' => $availableHere === null ? null : ['quantities' => [['name' => 'available', 'quantity' => $availableHere]]]]], ['MUG', 'CUP'], [1, 2]);

                return Http::response(['data' => ['productVariants' => ['nodes' => $nodes]]]);
            }
            if (str_contains($query, 'nodes(ids:')) {
                return Http::response(['data' => ['nodes' => array_map(fn ($id) => ['id' => $id, 'inventoryLevels' => $shape($levels[$id] ?? [], isset($secondPage[$id]))], $vars['ids'])]]);
            }

            return Http::response(['data' => ['node' => ['inventoryLevels' => $shape($secondPage[$vars['id']] ?? [], false)]]]);
        });

        return new ShopifyConnector(['shop' => 'acme', 'access_token' => 't'], ['role' => 'target', 'entities' => ['inventory']]);
    }

    public function test_shopify_leaves_a_product_that_has_stock_at_another_location(): void
    {
        $shop = $this->shopify(['item-1' => [[self::HERE, 'Shop location', 0, 0], [self::THERE, 'My Custom Location', 499, 499]], 'item-2' => [[self::THERE, 'My Custom Location', 0, 0]]]);

        $plan = $shop->plan('inventory', [$this->line(), $this->line('2', 'CUP')], ['warehouse' => self::HERE]);

        $this->assertSame(['skip', true], [$plan['1']['action'], $plan['1']['warn']]);
        $this->assertStringContainsString('another location (My Custom Location: 499)', $plan['1']['reason']);
        $this->assertSame('create', $plan['2']['action'], 'nothing held anywhere');
    }

    public function test_shopify_counts_stock_that_is_only_set_aside_for_orders_and_reads_every_page_of_locations(): void
    {
        $plan = $this->shopify(['item-1' => [[self::THERE, 'Back room', 0, 3]]])->plan('inventory', [$this->line()], ['warehouse' => self::HERE]);
        $this->assertStringContainsString('Back room: 3', $plan['1']['reason']);

        $plan = $this->shopify(['item-1' => [[self::THERE, 'Empty', 0, 0]]], secondPage: ['item-1' => [['gid://shopify/Location/9', 'Far depot', 4, 4]]])
            ->plan('inventory', [$this->line()], ['warehouse' => self::HERE]);
        $this->assertStringContainsString('Far depot: 4', $plan['1']['reason']);

        $plan = $this->shopify(['item-1' => [[self::HERE, 'Shop location', 0, 5]]], availableHere: 0)->plan('inventory', [$this->line()], ['warehouse' => self::HERE]);
        $this->assertSame('Already has 5 in stock at this location.', $plan['1']['reason']);
        $this->assertArrayNotHasKey('warn', $plan['1'], 'stock at the chosen place is an ordinary "already there"');
    }

    // ── The other systems ────────────────────────────────────────────────

    public function test_odoo_leaves_a_product_that_has_stock_in_another_warehouse(): void
    {
        $odoo = FakeOdoo::connector([
            'stock.warehouse' => [['id' => 1, 'name' => 'Main', 'lot_stock_id' => [6, 'WH/Stock']]],
            'product.product' => [['id' => 10, 'default_code' => 'MUG', 'qty_available' => 0.0, 'is_storable' => true], ['id' => 11, 'default_code' => 'CUP', 'qty_available' => 0.0, 'is_storable' => true]],
            'stock.quant' => [
                ['product_id' => [10, 'Mug'], 'location_id' => [20, 'OLD/Stock'], 'quantity' => 4.0],
                ['product_id' => [10, 'Mug'], 'location_id' => [20, 'OLD/Stock'], 'quantity' => 2.0],
                ['product_id' => [11, 'Cup'], 'location_id' => [20, 'OLD/Stock'], 'quantity' => 0.0],
            ],
        ]);

        $plan = $odoo->plan('inventory', [$this->line(), $this->line('2', 'CUP')], ['warehouse' => '1']);

        $this->assertStringContainsString('another location (OLD/Stock: 6)', $plan['1']['reason']);
        $this->assertSame('create', $plan['2']['action']);
    }

    public function test_cin7_leaves_a_product_that_has_stock_at_another_location_and_adds_up_its_batches(): void
    {
        Http::swap(new Factory());
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return Http::response(match (true) {
                str_ends_with($path, 'ref/location') => ['LocationList' => [['ID' => 'loc-1', 'Name' => 'Main Warehouse']]],
                str_ends_with($path, '/product') => ['Products' => [['ID' => 'a', 'SKU' => 'MUG'], ['ID' => 'b', 'SKU' => 'CUP']], 'Total' => 2],
                str_ends_with($path, 'ref/productavailability') => ['ProductAvailabilityList' => [
                    ['SKU' => 'MUG', 'Location' => 'Shed', 'OnHand' => 3], ['SKU' => 'MUG', 'Location' => 'Shed', 'OnHand' => 2], ['SKU' => 'MUG', 'Location' => 'Main Warehouse', 'OnHand' => 0],
                    ['SKU' => 'CUP', 'Location' => 'Main Warehouse', 'OnHand' => 8], ['SKU' => 'CUP', 'Location' => 'Main Warehouse', 'OnHand' => 0],
                ], 'Total' => 5],
                default => [],
            });
        });
        $cin7 = new Cin7Connector(['account_id' => 'abcdefgh-1234', 'application_key' => 'ijklmnop-5678']);

        $plan = $cin7->plan('inventory', [$this->line(), $this->line('2', 'CUP')], ['warehouse' => 'loc-1']);

        $this->assertStringContainsString('another location (Shed: 5)', $plan['1']['reason']);
        $this->assertSame('Already has stock in Main Warehouse.', $plan['2']['reason'], 'an empty second line does not hide the first');
    }

    public function test_brightpearl_leaves_a_product_that_has_stock_in_another_warehouse(): void
    {
        config(['connectors.brightpearl.retry_seconds' => 0]);
        Http::swap(new Factory());
        Http::fake(function (Request $request) {
            $url = $request->url();

            return Http::response(match (true) {
                str_contains($url, 'product-search') => ['response' => ['metaData' => ['columns' => [['name' => 'productId'], ['name' => 'SKU'], ['name' => 'stockTracked']], 'morePagesAvailable' => false], 'results' => [[7, 'MUG', true]]]],
                str_contains($url, 'product-availability/7') => ['response' => ['7' => ['warehouses' => ['3' => ['onHand' => 9]]]]],
                str_contains($url, 'warehouse-search') => ['response' => ['metaData' => ['columns' => [['name' => 'id'], ['name' => 'name']], 'morePagesAvailable' => false], 'results' => [[2, 'Main'], [3, 'Overflow']]]],
                default => ['response' => []],
            });
        });
        $brightpearl = new BrightpearlConnector(['api_domain' => 'ws-eu1.brightpearl.com', 'account_code' => 'acme', 'app_ref' => 'app-ref-123', 'account_token' => 'token-123456']);

        $plan = $brightpearl->plan('inventory', [$this->line()], ['warehouse' => '2']);

        $this->assertSame(['skip', true], [$plan['1']['action'], $plan['1']['warn']]);
        $this->assertStringContainsString(': 9)', $plan['1']['reason']);
    }

    // ── What the visitor sees ────────────────────────────────────────────

    public function test_the_warning_shows_on_the_dry_run_the_results_and_the_report_and_nothing_is_created(): void
    {
        $this->seed(PlatformSeeder::class);
        FakeConnector::reset();
        $warns = new class([]) extends FakeConnector
        {
            public function plan(string $entity, array $records, array $mapping = []): array
            {
                return $entity === 'inventory'
                    ? array_combine(array_column($records, 'source_ref'), array_map(fn () => StockElsewhere::skip(['My Custom Location' => 499]), $records))
                    : parent::plan($entity, $records, $mapping);
            }
        };
        config(['connectors.platforms.odoo.connector' => $warns::class, 'connectors.platforms.shopify.connector' => $warns::class]);
        Platform::where('slug', 'shopify')->update(['status' => Platform::STATUS_ACTIVE]);
        FakeConnector::$data = ['inventory' => [['source_ref' => '1', 'sku' => 'MUG', 'name' => 'Mug', 'quantity' => 7]]];

        $user = User::create(['name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'job_title' => 'COO']);
        $user->forceFill(['email_verified_at' => now(), 'web_session_token' => 'tok'])->save();
        $lead = Lead::create(['user_id' => $user->id, 'name' => 'Sam Lee', 'email' => $user->email, 'company' => 'Acme', 'job_title' => 'COO', 'status' => 'new']);
        $session = SyncSession::create(['user_id' => $user->id, 'lead_id' => $lead->id, 'source_platform_id' => Platform::where('slug', 'odoo')->value('id'),
            'target_platform_id' => Platform::where('slug', 'shopify')->value('id'), 'entities' => ['inventory'], 'current_step' => 5, 'last_activity_at' => now()]);
        $session->forceFill(['source_credentials' => ['host' => 'https://a.test', 'token' => 'good-token'], 'target_credentials' => ['host' => 'https://b.test', 'token' => 'good-token'],
            'source_verified_at' => now(), 'target_verified_at' => now()])->save();
        $this->actingAs($user)->withSession(['wizard_token' => 'tok', 'wizard_sessions' => [$session->uuid]]);

        $this->post(route('wizard.select', $session), ['counts' => ['inventory' => 1], 'mapping' => ['warehouse' => 'w1']])->assertSessionHasNoErrors();
        $this->post(route('wizard.dryrun', $session))->assertRedirect();
        $this->get(route('wizard.step', [$session, 6]))->assertOk()
            ->assertSee('0 would be created')->assertSee('Stock not copied: this product already has stock at another location (My Custom Location: 499)');

        // MySQL keeps JSON with a space after the colon (seen as the warning missing on the live site); MariaDB does not.
        foreach (\Illuminate\Support\Facades\DB::table('sync_run_records')->get(['id', 'payload']) as $row) {
            \Illuminate\Support\Facades\DB::table('sync_run_records')->where('id', $row->id)->update(['payload' => str_replace(['":', ',"'], ['": ', ', "'], $row->payload)]);
        }
        $this->assertStringContainsString('"warn": true', (string) \Illuminate\Support\Facades\DB::table('sync_run_records')->value('payload'));
        $this->get(route('wizard.step', [$session, 6]))->assertOk()->assertSee('Stock not copied: this product already has stock at another location (My Custom Location: 499)');

        $engine = app(SyncEngine::class);
        $engine->queueLive($session->fresh());
        $engine->runQueued($session->fresh());

        $this->assertSame([], FakeConnector::$created);
        $this->get(route('wizard.step', [$session, 7]))->assertOk()
            ->assertSee('Nothing was copied. See why below.')->assertDontSee('Everything already existed')->assertSee('1 record with something to know')->assertSee('Not copied')->assertSee('My Custom Location: 499');
        $csv = $this->get(route('wizard.report', $session))->assertOk()->getContent();
        $this->assertStringContainsString('Not copied', $csv);
        $this->assertStringContainsString('My Custom Location: 499', $csv);
    }
}
