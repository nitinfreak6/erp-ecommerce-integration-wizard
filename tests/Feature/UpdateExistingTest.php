<?php

namespace Tests\Feature;

use App\Connectors\ConnectorException;
use App\Connectors\Contracts\SuppliesProductUpdates;
use App\Connectors\Contracts\UpdatesProducts;
use App\Connectors\Shopify\ShopifyConnector;
use App\Connectors\Support\Variants;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncRun;
use App\Models\SyncRunRecord;
use App\Models\SyncSession;
use App\Models\User;
use App\Services\FreeLimits;
use App\Services\ResultsReport;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeConnector;
use Tests\TestCase;

/** A pretend pair that can update: SKU-1 differs from the target, SKU-2 is the same there. */
class UpdatingFakeConnector extends FakeConnector implements SuppliesProductUpdates, UpdatesProducts
{
    /** @var list<array<string,mixed>> */
    public static array $updated = [];

    public static int $asked = 0;

    public static bool $refuses = false;

    public function planUpdates(array $records, array $plan, array $mapping = []): array
    {
        self::$asked++;
        foreach ($records as $r) {
            $ref = (string) $r['source_ref'];
            if ($plan[$ref]['exists'] ?? false) {
                $plan[$ref] = $r['sku'] === 'SKU-1'
                    ? ['action' => 'update', 'reason' => null, 'changes' => [['label' => 'Price', 'from' => '9.00', 'to' => '11.00']], 'apply' => ['sku' => $r['sku']]]
                    : ['action' => 'skip', 'reason' => 'A product with this SKU already exists, and there is nothing to change.'];
            }
        }

        return $plan;
    }

    public function updateTerms(): array
    {
        return ['changes' => 'the price', 'kept' => 'Everything else stays as it is.', 'public' => false];
    }

    public function update(array $decision): string
    {
        if (self::$refuses) {
            throw new ConnectorException('The platform refused the change.');
        }
        self::$updated[] = $decision['apply'];

        return 'changed-'.$decision['apply']['sku'];
    }
}

class UpdateExistingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
        FakeConnector::reset();
        UpdatingFakeConnector::$updated = [];
        UpdatingFakeConnector::$asked = 0;
        UpdatingFakeConnector::$refuses = false;
        config(['connectors.platforms.odoo.connector' => UpdatingFakeConnector::class, 'connectors.platforms.shopify.connector' => UpdatingFakeConnector::class]);
        Platform::where('slug', 'shopify')->update(['status' => Platform::STATUS_ACTIVE]);

        $this->user = User::create(['name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'job_title' => 'COO']);
        $this->user->forceFill(['email_verified_at' => now(), 'web_session_token' => 'tok'])->save();
        $this->lead = Lead::create(['user_id' => $this->user->id, 'name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'job_title' => 'COO', 'status' => 'new']);

        FakeConnector::$data = ['products' => FakeConnector::products(3)];
        FakeConnector::$existing = ['SKU-1', 'SKU-2'];   // SKU-3 is new
    }

    private function wizardSession(): SyncSession
    {
        $session = SyncSession::create(['user_id' => $this->user->id, 'lead_id' => $this->lead->id,
            'source_platform_id' => Platform::where('slug', 'odoo')->value('id'), 'target_platform_id' => Platform::where('slug', 'shopify')->value('id'),
            'entities' => ['products'], 'current_step' => 5, 'last_activity_at' => now()]);
        $session->forceFill(['source_credentials' => ['host' => 'https://a.test', 'token' => 'good-token'], 'target_credentials' => ['host' => 'https://b.test', 'token' => 'good-token'],
            'source_verified_at' => now(), 'target_verified_at' => now()])->save();
        $this->actingAs($this->user)->withSession(['wizard_token' => 'tok', 'wizard_sessions' => [$session->uuid]]);

        return $session;
    }

    private function choose(SyncSession $session, bool $update): void
    {
        $this->post(route('wizard.select', $session), ['counts' => ['products' => 3]] + ($update ? ['update_existing' => '1'] : []))->assertSessionHasNoErrors();
    }

    public function test_the_choice_is_offered_off_and_without_it_nothing_is_updated(): void
    {
        $session = $this->wizardSession();
        $html = $this->get(route('wizard.step', [$session, 5]))->assertOk()->assertSee('Also update products that already exist')->getContent();
        $this->assertMatchesRegularExpression('/name="update_existing" value="1"(?![^>]*\schecked)[^>]*>/', $html, 'off until ticked');

        $this->choose($session, false);
        $this->get(route('wizard.step', [$session, 6]))->assertOk()->assertSee('Create only: nothing that already exists')->assertDontSee('Updates are on');
        $this->post(route('wizard.dryrun', $session));
        $this->get(route('wizard.step', [$session, 6]))->assertDontSee('would be updated')->assertDontSee('What would change');
        $this->post(route('wizard.run', $session));
        app(\App\Services\SyncEngine::class)->runQueued($session->fresh());

        $this->assertSame(0, UpdatingFakeConnector::$asked, 'existing products are not even looked at');
        $this->assertSame([], UpdatingFakeConnector::$updated);
        $this->assertSame(['skipped_duplicate', 'skipped_duplicate', 'created'], SyncRunRecord::whereRelation('run', 'mode', SyncRun::MODE_LIVE)->orderBy('id')->pluck('status')->all());
    }

    public function test_the_dry_run_shows_each_change_and_changes_nothing(): void
    {
        $session = $this->wizardSession();
        $this->choose($session, true);
        $this->assertTrue($session->fresh()->selection['update_existing']);
        $this->post(route('wizard.dryrun', $session));

        $this->get(route('wizard.step', [$session, 6]))->assertOk()
            ->assertSee('Updates are on')->assertDontSee('Create only: nothing')
            ->assertSee('1 would be created')->assertSee('1 would be updated')->assertSee('1 already exists (skipped)')
            ->assertSeeInOrder(['What would change in Shopify', 'Product 1', 'SKU-1', 'Price', '9.00', '11.00']);
        $this->assertSame([], UpdatingFakeConnector::$updated);
        $this->assertSame([], FakeConnector::$created);

        // Ticking it again from the records page keeps it ticked.
        $this->assertMatchesRegularExpression('/name="update_existing"[^>]*\schecked/', $this->get(route('wizard.step', [$session, 5]))->getContent());
    }

    public function test_a_real_run_updates_and_the_results_report_it(): void
    {
        $session = $this->wizardSession();
        $this->choose($session, true);
        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session))->assertSessionMissing('connect_error');
        app(\App\Services\SyncEngine::class)->runQueued($session->fresh());

        $this->assertSame([['sku' => 'SKU-1']], UpdatingFakeConnector::$updated);
        $this->assertCount(1, FakeConnector::$created);
        $record = SyncRunRecord::whereRelation('run', 'mode', SyncRun::MODE_LIVE)->where('match_key', 'SKU-1')->firstOrFail();
        $this->assertSame(['updated', 'changed-SKU-1', 'Price: 9.00 → 11.00.'], [$record->status, $record->target_ref, $record->message]);

        $this->get(route('wizard.step', [$session, 7]))->assertOk()
            ->assertSee('All done. 1 created and 1 updated in Shopify.')->assertSee('1 created')->assertSee('1 updated')->assertSee('Price: 9.00 → 11.00.');
        $report = app(ResultsReport::class);
        $this->assertSame(['created' => 1, 'updated' => 1, 'skipped' => 1, 'failed' => 0, 'total' => 3, 'failed_runs' => 0], $report->totals($report->runs($session->fresh())));
        $this->assertStringContainsString('Updated,"Price: 9.00 → 11.00."', $report->csv($session->fresh()));

        // An update was moved too: both count towards the free total.
        $this->assertSame(2, app(FreeLimits::class)->for($session->fresh())['used']);
    }

    public function test_a_refused_update_is_a_problem_to_fix(): void
    {
        UpdatingFakeConnector::$refuses = true;
        $session = $this->wizardSession();
        $this->choose($session, true);
        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));
        app(\App\Services\SyncEngine::class)->runQueued($session->fresh());

        $record = SyncRunRecord::whereRelation('run', 'mode', SyncRun::MODE_LIVE)->where('match_key', 'SKU-1')->firstOrFail();
        $this->assertSame(['failed', 'The platform refused the change.'], [$record->status, $record->message]);
        $this->assertSame(1, $record->run->failed);
        $this->assertSame(1, app(FreeLimits::class)->for($session->fresh())['used'], 'only what was really moved counts');
    }

    public function test_turning_updates_on_needs_a_new_dry_run(): void
    {
        $session = $this->wizardSession();
        $this->choose($session, false);
        $this->post(route('wizard.dryrun', $session));
        $engine = app(\App\Services\SyncEngine::class);
        $before = $engine->fingerprint($session->fresh());

        // Even if something kept the old dry run mark, the choice itself is part of what was checked.
        $session->refresh()->forceFill(['selection' => ['update_existing' => true] + (array) $session->selection])->save();
        $this->assertNotSame($before, $engine->fingerprint($session->fresh()));
        $this->post(route('wizard.run', $session))->assertSessionHas('connect_error', 'Run the dry run first. Your choices changed since the last one.');
    }

    public function test_a_pair_that_cannot_update_is_not_offered_it_even_when_the_form_is_forged(): void
    {
        config(['connectors.platforms.odoo.connector' => FakeConnector::class, 'connectors.platforms.shopify.connector' => FakeConnector::class]);
        $session = $this->wizardSession();
        $this->get(route('wizard.step', [$session, 5]))->assertOk()->assertDontSee('Also update products');

        $this->choose($session, true);
        $this->assertArrayNotHasKey('update_existing', $session->fresh()->selection);
        $this->get(route('wizard.step', [$session, 6]))->assertSee('Create only: nothing that already exists');
    }

    // ── The real Shopify connector ───────────────────────────────────────

    /** @var list<array{query:string,variables:array<string,mixed>}> */
    private array $sent = [];

    /** @param list<array<string,mixed>> $variants what the shop holds */
    private function shop(array $variants, ?string $variantError = null): ShopifyConnector
    {
        Http::swap(new Factory());
        Http::fake(function (Request $request) use ($variants, $variantError) {
            $query = (string) ($request->data()['query'] ?? '');
            $this->sent[] = ['query' => $query, 'variables' => (array) ($request->data()['variables'] ?? [])];
            if (str_contains($query, 'productVariantsBulkUpdate')) {
                return Http::response(['data' => ['productVariantsBulkUpdate' => ['userErrors' => $variantError ? [['message' => $variantError]] : []]]]);
            }
            if (str_contains($query, 'productUpdate')) {
                return Http::response(['data' => ['productUpdate' => ['product' => ['id' => 'x'], 'userErrors' => []]]]);
            }

            return Http::response(['data' => ['productVariants' => ['nodes' => $variants, 'pageInfo' => ['hasNextPage' => false]]]]);
        });

        return new ShopifyConnector(['shop' => 'acme', 'access_token' => 't'], ['role' => 'target', 'entities' => ['products']]);
    }

    private function held(int $id, string $sku, array $variant = [], array $product = []): array
    {
        return $variant + ['id' => "gid://shopify/ProductVariant/$id", 'sku' => $sku, 'price' => '250.00', 'barcode' => '111',
            'inventoryItem' => ['harmonizedSystemCode' => '610910', 'measurement' => ['weight' => ['value' => 500.0, 'unit' => 'GRAMS']]],
            'product' => $product + ['id' => "gid://shopify/Product/$id", 'title' => 'Mug', 'descriptionHtml' => "<p>A mug.</p>\n<p>Holds tea.</p>", 'vendor' => 'Acme',
                'category' => null, 'variantsCount' => ['count' => 1]]];
    }

    private function mug(array $with = []): array
    {
        return $with + ['source_ref' => '1', 'sku' => 'MUG', 'name' => 'Mug', 'price' => 250.0, 'barcode' => '111', 'weight' => 0.5, 'hs_code' => '6109.10',
            'vendor' => 'Acme', 'description_html' => '<div>A mug.<br>Holds tea.</div>'];
    }

    /** @return array<string,mixed> */
    private function planFor(ShopifyConnector $shop, array $records, array $mapping = []): array
    {
        return $shop->planUpdates($records, array_fill_keys(array_column($records, 'source_ref'), ['action' => 'skip', 'reason' => 'x', 'exists' => true]), $mapping);
    }

    public function test_a_product_that_says_the_same_is_left_alone_whatever_its_layout(): void
    {
        $plan = $this->planFor($this->shop([$this->held(1, 'MUG')]), [$this->mug()]);

        $this->assertSame(['action' => 'skip', 'reason' => 'A product with this SKU already exists, and there is nothing to change.'], $plan['1']);
    }

    public function test_every_difference_is_listed_and_sent_and_status_stock_and_pictures_are_never_sent(): void
    {
        $shop = $this->shop([$this->held(1, 'MUG')]);
        $record = $this->mug(['name' => 'Big Mug', 'price' => 300.0, 'barcode' => '222', 'weight' => 0.75, 'hs_code' => '6912.00', 'vendor' => 'Beta',
            'description_html' => '<p>A bigger mug.</p>', 'published' => false, 'media' => [['ref' => 'x']], 'quantity' => 5, 'cost' => 1.0,
            'category_match' => ['kind' => 'category', 'path' => [['key' => 'cat:1', 'name' => 'Goods']]]]);
        $mapping = ['categories' => ['cat:1' => ['id' => 'gid://shopify/TaxonomyCategory/hg-1', 'name' => 'Home > Mugs']]];

        $decision = $this->planFor($shop, [$record], $mapping)['1'];

        $this->assertSame('update', $decision['action']);
        $this->assertSame([
            ['label' => 'Name', 'from' => 'Mug', 'to' => 'Big Mug'],
            ['label' => 'Description', 'from' => 'A mug. Holds tea.', 'to' => 'A bigger mug.'],
            ['label' => 'Vendor', 'from' => 'Acme', 'to' => 'Beta'],
            ['label' => 'Category', 'from' => '(empty)', 'to' => 'Home > Mugs'],
            ['label' => 'Price', 'from' => '250.00', 'to' => '300.00'],
            ['label' => 'Barcode', 'from' => '111', 'to' => '222'],
            ['label' => 'Weight', 'from' => '0.5 kg', 'to' => '0.75 kg'],
            ['label' => 'HS code', 'from' => '610910', 'to' => '691200'],
        ], $decision['changes']);

        $this->sent = [];
        $this->assertSame('1', $shop->update($decision));
        $this->assertCount(2, $this->sent);
        $this->assertSame(['product' => ['id' => 'gid://shopify/Product/1', 'title' => 'Big Mug', 'descriptionHtml' => '<p>A bigger mug.</p>', 'vendor' => 'Beta', 'category' => 'gid://shopify/TaxonomyCategory/hg-1']], $this->sent[0]['variables']);
        $this->assertSame(['productId' => 'gid://shopify/Product/1', 'variants' => [[
            'id' => 'gid://shopify/ProductVariant/1', 'price' => '300.00', 'barcode' => '222',
            'inventoryItem' => ['measurement' => ['weight' => ['value' => 0.75, 'unit' => 'KILOGRAMS']], 'harmonizedSystemCode' => '691200'],
        ]]], $this->sent[1]['variables']);
    }

    public function test_empty_values_in_the_source_never_empty_the_shop(): void
    {
        $record = $this->mug(['price' => 0, 'barcode' => null, 'weight' => 0, 'hs_code' => 'n/a', 'vendor' => '', 'description_html' => '<p> </p>', 'description' => null]);

        $this->assertSame('skip', $this->planFor($this->shop([$this->held(1, 'MUG')]), [$record])['1']['action']);
    }

    public function test_only_what_differs_is_sent(): void
    {
        $shop = $this->shop([$this->held(1, 'MUG')]);
        $decision = $this->planFor($shop, [$this->mug(['price' => 260.0])])['1'];
        $this->sent = [];
        $shop->update($decision);

        $this->assertCount(1, $this->sent, 'the product itself is not touched');
        $this->assertStringContainsString('productVariantsBulkUpdate', $this->sent[0]['query']);
        $this->assertSame([['id' => 'gid://shopify/ProductVariant/1', 'price' => '260.00']], $this->sent[0]['variables']['variants']);
    }

    public function test_when_it_is_not_clear_which_product_is_meant_nothing_changes(): void
    {
        $twice = $this->planFor($this->shop([$this->held(1, 'MUG'), $this->held(2, 'mug')]), [$this->mug(['price' => 300.0])])['1'];
        $this->assertSame(['skip', true], [$twice['action'], $twice['warn']]);
        $this->assertStringContainsString('more than one product in Shopify has this SKU', $twice['reason']);

        $both = $this->planFor($this->shop([$this->held(1, 'MUG')]), [$this->mug(['price' => 300.0]), $this->mug(['source_ref' => '2', 'sku' => 'mug', 'price' => 400.0])]);
        $this->assertSame(['skip', 'skip'], [$both['1']['action'], $both['2']['action']]);
        $this->assertStringContainsString('used more than once in your source', $both['1']['reason']);

        // The search is fuzzy: another SKU that only looks like it does not count.
        $other = $this->planFor($this->shop([$this->held(1, 'MUG-2')]), [$this->mug(['price' => 300.0])])['1'];
        $this->assertStringContainsString('did not return the product', $other['reason']);
    }

    public function test_one_option_of_a_larger_product_changes_only_its_own_figures(): void
    {
        $shop = $this->shop([$this->held(1, 'MUG', [], ['title' => 'All Mugs', 'vendor' => 'Shop', 'variantsCount' => ['count' => 3]])]);

        $decision = $this->planFor($shop, [$this->mug(['price' => 300.0])])['1'];

        $this->assertSame(['Price'], array_column($decision['changes'], 'label'));
        $this->assertSame([], $decision['apply']['product']);
        $this->assertStringContainsString('one option of a product with other options', $decision['reason']);
    }

    public function test_the_variants_of_one_product_change_it_once_with_the_products_own_name(): void
    {
        $product = ['id' => 'gid://shopify/Product/9', 'title' => 'Tee', 'vendor' => 'Acme', 'variantsCount' => ['count' => 2]];
        $held = [
            ['product' => $product + ['descriptionHtml' => '', 'category' => null]] + $this->held(1, 'TEE-S'),
            ['product' => $product + ['descriptionHtml' => '', 'category' => null]] + $this->held(2, 'TEE-L'),
        ];
        $variant = fn (string $ref, string $sku, string $size) => $this->mug(['source_ref' => $ref, 'sku' => $sku, 'name' => "Soft Tee - $size", 'description_html' => null,
            'price' => 300.0, 'group' => Variants::group('odoo:5', 'Soft Tee', 2, ['Size' => $size])]);

        $plan = $this->planFor($this->shop($held), [$variant('1', 'TEE-S', 'S'), $variant('2', 'TEE-L', 'L')]);

        $this->assertSame(['Name', 'Price'], array_column($plan['1']['changes'], 'label'));
        $this->assertSame('Soft Tee', $plan['1']['apply']['product']['title']);
        $this->assertSame(['Price'], array_column($plan['2']['changes'], 'label'));
        $this->assertSame([], $plan['2']['apply']['product']);

        // The shop's product holds options from a second source product too: its name is not ours to change.
        $mixed = $variant('2', 'TEE-L', 'L');
        $mixed['group'] = Variants::group('odoo:6', 'Other Tee', 2, ['Size' => 'L']);
        $plan = $this->planFor($this->shop($held), [$variant('1', 'TEE-S', 'S'), $mixed]);
        $this->assertSame([['Price'], ['Price']], [array_column($plan['1']['changes'], 'label'), array_column($plan['2']['changes'], 'label')]);
    }

    public function test_a_half_made_update_says_how_far_it_got(): void
    {
        $shop = $this->shop([$this->held(1, 'MUG')], 'Price is not valid.');
        $decision = $this->planFor($shop, [$this->mug(['name' => 'Big Mug', 'price' => 300.0])])['1'];

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessage('Only partly updated: the product details changed, but the price, barcode, weight or HS code did not.');
        $shop->update($decision);
    }
}
