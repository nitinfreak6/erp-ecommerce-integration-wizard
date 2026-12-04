<?php

namespace Tests\Feature;

use App\Mail\HotLeadMail;
use App\Mail\SupportRequestMail;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncRun;
use App\Models\SyncSession;
use App\Models\User;
use App\Services\FreeLimits;
use App\Services\LeadScorer;
use App\Services\SyncEngine;
use App\Services\WizardSettings;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeConnector;
use Tests\TestCase;

class TransferStepsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
        Mail::fake();
        FakeConnector::reset();
        config([
            'connectors.platforms.odoo.connector' => FakeConnector::class,
            'connectors.platforms.shopify.connector' => FakeConnector::class,
        ]);
        Platform::where('slug', 'shopify')->update(['status' => Platform::STATUS_ACTIVE]);

        $this->user = User::create(['name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'job_title' => 'COO']);
        $this->user->forceFill(['email_verified_at' => now(), 'web_session_token' => 'tok'])->save();
        $this->lead = Lead::create([
            'user_id' => $this->user->id, 'name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme',
            'job_title' => 'COO', 'status' => 'new',
        ]);
    }

    /** A signed-in visitor at step 6 with both systems connected. */
    private function sessionAtStep6(array $entities = ['products'], int $step = 5): SyncSession
    {
        $session = SyncSession::create([
            'user_id' => $this->user->id, 'lead_id' => $this->lead->id,
            'source_platform_id' => Platform::where('slug', 'odoo')->value('id'),
            'target_platform_id' => Platform::where('slug', 'shopify')->value('id'),
            'entities' => $entities, 'current_step' => $step, 'last_activity_at' => now(),
        ]);
        // Credentials are not mass-assignable on purpose.
        $session->forceFill([
            'source_credentials' => ['host' => 'https://a.test', 'token' => 'good-token'],
            'target_credentials' => ['host' => 'https://b.test', 'token' => 'good-token'],
            'source_verified_at' => now(), 'target_verified_at' => now(),
        ])->save();
        $this->actingAs($this->user)->withSession(['wizard_token' => 'tok', 'wizard_sessions' => [$session->uuid]]);

        return $session;
    }

    private function select(SyncSession $session, array $counts, array $mapping = []): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('wizard.select', $session), ['counts' => $counts, 'mapping' => $mapping]);
    }

    // ── Step 6 ───────────────────────────────────────────────────────────

    public function test_step_six_shows_counts_limits_and_only_the_mapping_the_target_applies(): void
    {
        FakeConnector::$data = ['products' => FakeConnector::products(3), 'inventory' => [['source_ref' => '1', 'sku' => 'SKU-1', 'name' => 'P', 'quantity' => 5]]];
        $session = $this->sessionAtStep6(['products', 'inventory']);

        $this->get(route('wizard.step', [$session, 5]))->assertOk()
            ->assertSee('3 available in Odoo (each size or colour counts as one).', false)
            ->assertSee('1 available in Odoo. The free plan')   // stock levels need no such note
            ->assertSee('The free plan moves up to')
            ->assertSee('Stock location')
            ->assertSee('Main')->assertSee('Spare');

        // Products only: the target has nothing to map, so no mapping box appears.
        $session = $this->sessionAtStep6(['products']);
        $this->get(route('wizard.step', [$session, 5]))->assertOk()->assertDontSee('Where it goes');
    }

    public function test_step_six_is_not_reachable_early_or_by_someone_else(): void
    {
        $session = $this->sessionAtStep6(['products'], step: 4);
        $this->get(route('wizard.step', [$session, 5]))->assertRedirect(route('wizard.step', [$session, 4]));
        $this->select($session, ['products' => 1]);
        $this->assertNull($session->fresh()->selection);

        auth()->logout();
        $this->flushSession();
        $this->get(route('wizard.step', [$session, 5]))->assertNotFound();
    }

    public function test_selection_is_saved_and_leads_to_review(): void
    {
        FakeConnector::$data = ['products' => FakeConnector::products(10), 'inventory' => [['source_ref' => '1', 'sku' => 'SKU-1', 'name' => 'P', 'quantity' => 5]]];
        $session = $this->sessionAtStep6(['products', 'inventory']);

        $this->select($session, ['products' => 8, 'inventory' => 1], ['warehouse' => 'w2'])
            ->assertRedirect(route('wizard.step', [$session, 6]));

        $fresh = $session->fresh();
        $this->assertSame(['products' => 8, 'inventory' => 1], $fresh->selection['counts']);
        $this->assertSame(['warehouse' => 'w2'], $fresh->mapping);
        $this->assertSame('Spare', $fresh->selection['labels']['Stock location']);
        $this->assertSame(6, $fresh->current_step);
    }

    public function test_coming_back_keeps_a_zero_as_zero_and_never_fills_in_more_than_the_limit(): void
    {
        FakeConnector::$data = [
            'products' => FakeConnector::products(40),
            'inventory' => array_map(fn ($i) => ['source_ref' => (string) $i, 'sku' => "SKU-$i", 'name' => 'P', 'quantity' => 5], range(1, 24)),
        ];
        $session = $this->sessionAtStep6(['products', 'inventory']);
        $defaults = fn () => $this->get(route('wizard.step', [$session, 5]))->viewData('defaults');

        $this->assertSame(['products' => 40, 'inventory' => 10], $defaults(), 'first visit: as much as the limit allows');

        // Products set to 0 last time. A zero is not saved, and must not turn back into "all of them".
        $this->select($session, ['products' => 0, 'inventory' => 24], ['warehouse' => 'w1']);
        $this->assertSame(['products' => 0, 'inventory' => 24], $defaults());

        // The limit can be lower next time (records already moved, or the admin lowered it).
        app(WizardSettings::class)->save('free_limits', ['records_per_run' => 20] + app(WizardSettings::class)->group('free_limits'));
        $this->assertSame(['products' => 0, 'inventory' => 20], $defaults());
    }

    public function test_selection_is_validated_against_the_real_data(): void
    {
        FakeConnector::$data = ['products' => FakeConnector::products(3), 'inventory' => [['source_ref' => '1', 'sku' => 'SKU-1', 'name' => 'P', 'quantity' => 5]]];
        $session = $this->sessionAtStep6(['products', 'inventory']);

        $this->select($session, ['products' => 4, 'inventory' => 1], ['warehouse' => 'w1'])->assertSessionHasErrors('counts.products');   // only 3 exist
        $this->select($session, ['products' => 0, 'inventory' => 0], ['warehouse' => 'w1'])->assertSessionHasErrors('counts');           // nothing chosen
        $this->select($session, ['products' => 1, 'inventory' => 1])->assertSessionHasErrors('mapping.warehouse');                         // required mapping missing
        $this->select($session, ['products' => 1, 'inventory' => 1], ['warehouse' => 'not-a-real-one'])->assertSessionHasErrors('mapping.warehouse');
        $this->select($session, ['products' => -2, 'inventory' => 1], ['warehouse' => 'w1'])->assertSessionHasErrors('counts.products');

        $this->assertNull($session->fresh()->selection);
    }

    public function test_over_the_free_limit_is_refused_and_contact_us_flags_the_lead(): void
    {
        FakeConnector::$data = ['products' => FakeConnector::products(60)];
        $session = $this->sessionAtStep6();

        $this->select($session, ['products' => 51])->assertSessionHas('over_limit', ['total' => 51, 'cap' => 50]);
        $this->assertNull($session->fresh()->selection, 'nothing is saved when over the limit');

        $this->get(route('wizard.step', [$session, 5]))->assertOk()->assertSee('over the free limit');

        $this->post(route('wizard.more', $session))->assertSessionHas('status');
        $this->assertSame('over_limit', $this->lead->fresh()->status);

        // Within the limit still works afterwards.
        $this->select($session, ['products' => 50])->assertRedirect(route('wizard.step', [$session, 6]));
    }

    // ── Free limits ──────────────────────────────────────────────────────

    public function test_limits_follow_settings_topups_campaigns_and_what_was_already_moved(): void
    {
        $session = $this->sessionAtStep6();
        $limits = app(FreeLimits::class);

        $this->assertSame(['per_run' => 50, 'per_flow' => 100, 'topup' => 0, 'used' => 0, 'cap' => 50], $limits->for($session));

        app(WizardSettings::class)->save('free_limits', ['records_per_run' => 20, 'records_per_flow' => 30]);
        $this->assertSame(20, $limits->for($session)['cap']);

        // 25 already created in this sync leaves 5 of the 30 for the whole flow.
        SyncRun::create(['sync_session_id' => $session->id, 'entity' => 'products', 'mode' => 'live', 'status' => 'completed', 'created' => 25]);
        SyncRun::create(['sync_session_id' => $session->id, 'entity' => 'products', 'mode' => 'dry_run', 'status' => 'completed', 'created' => 99]); // dry runs never count
        $this->assertSame(5, $limits->for($session)['cap']);

        // An admin top-up raises both limits.
        $this->lead->update(['topup_records' => 50]);
        $this->assertSame(['per_run' => 70, 'per_flow' => 80, 'topup' => 50, 'used' => 25, 'cap' => 55], $limits->for($session->fresh()));

        // A campaign code can raise the per-run limit.
        app(WizardSettings::class)->save('free_limits', ['records_per_run' => 20, 'records_per_flow' => 30, 'campaigns' => [['code' => 'expo26', 'records_per_run' => 200]]]);
        $this->lead->update(['topup_records' => 0, 'campaign' => 'EXPO26']);
        $this->assertSame(200, $limits->for($session->fresh())['per_run']);
    }

    // ── Lead scoring ─────────────────────────────────────────────────────

    public function test_lead_is_scored_hot_warm_or_cold_from_the_admin_weights(): void
    {
        $scorer = app(LeadScorer::class);

        $hot = Lead::make(['email' => 'cto@bigshop.com', 'job_title' => 'CTO', 'sku_count' => 9000, 'monthly_orders' => 6000,
            'channels' => ['shopify', 'amazon'], 'timeline' => 'now']);
        $result = $scorer->evaluate($hot);
        $this->assertSame(100, $result['score'], 'capped at 100');
        $this->assertSame('hot', $result['temperature']);

        $warm = Lead::make(['email' => 'ops@shop.com', 'job_title' => 'Buyer', 'sku_count' => 800, 'monthly_orders' => 100, 'channels' => ['b2b'], 'timeline' => 'quarter']);
        $this->assertSame(['score' => 40, 'temperature' => 'warm'], array_intersect_key($scorer->evaluate($warm), ['score' => 1, 'temperature' => 1]));

        $cold = Lead::make(['email' => 'someone@gmail.com', 'job_title' => 'Student', 'sku_count' => 10, 'timeline' => 'exploring']);
        $this->assertSame(['score' => 0, 'temperature' => 'cold'], array_intersect_key($scorer->evaluate($cold), ['score' => 1, 'temperature' => 1]));

        // Admin changes bite: with the hot threshold at 20 the warm lead becomes hot.
        app(WizardSettings::class)->save('lead_rules', ['hot_threshold' => 20]);
        $this->assertSame('hot', $scorer->evaluate($warm)['temperature']);
    }

    public function test_step_six_scores_the_lead_and_sends_one_hot_alert(): void
    {
        app(WizardSettings::class)->save('lead_rules', ['routing' => ['hot_alert_email' => 'sales@us.test'], 'hot_threshold' => 30]);
        $this->lead->update(['sku_count' => 6000, 'monthly_orders' => 6000, 'timeline' => 'now', 'channels' => ['a', 'b']]);
        FakeConnector::$data = ['products' => FakeConnector::products(5)];
        $session = $this->sessionAtStep6();

        $this->select($session, ['products' => 2]);
        $this->select($session, ['products' => 3]); // scoring again must not alert again

        $lead = $this->lead->fresh();
        $this->assertSame('hot', $lead->temperature);
        $this->assertGreaterThan(30, $lead->score);
        $this->assertNotNull($lead->hot_alert_sent_at);
        Mail::assertSent(HotLeadMail::class, 1);
        Mail::assertSent(HotLeadMail::class, fn ($m) => $m->hasTo('sales@us.test'));
    }

    public function test_no_alert_is_sent_without_an_address_or_for_a_cold_lead(): void
    {
        FakeConnector::$data = ['products' => FakeConnector::products(5)];
        $session = $this->sessionAtStep6();
        $this->select($session, ['products' => 2]);

        $this->assertNotNull($this->lead->fresh()->temperature);
        $this->assertNull($this->lead->fresh()->hot_alert_sent_at);
        Mail::assertNothingSent();
    }

    // ── Step 7: dry run and transfer ─────────────────────────────────────

    private function readyForReview(array $entities = ['products'], array $counts = ['products' => 4], array $mapping = []): SyncSession
    {
        FakeConnector::$data = ['products' => FakeConnector::products(10), 'inventory' => array_map(
            fn ($i) => ['source_ref' => (string) $i, 'sku' => "SKU-$i", 'name' => "Product $i", 'quantity' => 5], range(1, 3)
        )];
        $session = $this->sessionAtStep6($entities);
        $this->select($session, $counts, $mapping)->assertRedirect(route('wizard.step', [$session, 6]));

        return $session->fresh();
    }

    public function test_dry_run_creates_nothing_and_unlocks_the_transfer(): void
    {
        FakeConnector::reset();
        $session = $this->readyForReview();
        FakeConnector::$existing = ['SKU-2'];

        $this->get(route('wizard.step', [$session, 6]))->assertOk()->assertSee('Do the dry run first');
        $this->post(route('wizard.dryrun', $session))->assertRedirect(route('wizard.step', [$session, 6]));

        $this->assertSame([], FakeConnector::$created, 'a dry run writes nothing');
        $run = $session->runs()->where('mode', 'dry_run')->firstOrFail();
        $this->assertSame([4, 3, 1, 0], [$run->total, $run->created, $run->skipped, $run->failed]);
        $this->assertSame(['would_create', 'skipped_duplicate', 'would_create', 'would_create'], $run->records()->orderBy('id')->pluck('status')->all());

        $this->get(route('wizard.step', [$session, 6]))->assertOk()
            ->assertSee('3 would be created')->assertSee('1 already exist')->assertSee('Run the transfer');
    }

    public function test_dry_run_lists_records_that_have_problems(): void
    {
        $session = $this->readyForReview();
        FakeConnector::$data['products'][0]['sku'] = null;

        $this->post(route('wizard.dryrun', $session));

        $this->get(route('wizard.step', [$session, 6]))->assertOk()
            ->assertSee('1 with problems')->assertSee('has no SKU');
    }

    public function test_a_bundle_note_travels_from_the_dry_run_to_the_results_and_the_report(): void
    {
        $session = $this->readyForReview(counts: ['products' => 3]);
        FakeConnector::$data['products'][1]['bundle'] = 'kit';
        FakeConnector::$data['products'][1]['note'] = 'Bundle (kit). It is created as one product.';

        $this->post(route('wizard.dryrun', $session));
        $dry = $session->runs()->where('mode', 'dry_run')->firstOrFail();
        $this->assertSame([3, 0, 0], [$dry->created, $dry->skipped, $dry->failed], 'a note is not a problem');
        $this->assertSame('Bundle (kit). It is created as one product.', $dry->records()->where('match_key', 'SKU-2')->value('message'));
        $this->assertNull($dry->records()->where('match_key', 'SKU-1')->value('message'));
        $this->get(route('wizard.step', [$session, 6]))->assertOk()->assertSee('It is created as one product.')->assertSee('0 with problems');

        $this->post(route('wizard.run', $session));
        $this->assertCount(3, FakeConnector::$created, 'the bundle is created like any other product');
        $live = $session->runs()->where('mode', 'live')->firstOrFail();
        $this->assertSame([3, 0], [$live->created, $live->failed]);

        $this->get(route('wizard.step', [$session, 7]))->assertOk()
            ->assertSee('1 record with something to know')->assertSee('It is created as one product.')
            ->assertSee('All done. 3 records moved');

        $csv = $this->get(route('wizard.report', $session))->assertOk()->getContent();
        $this->assertStringContainsString('Bundle (kit). It is created as one product.', $csv);
    }

    public function test_a_note_never_hides_a_real_problem_or_a_duplicate(): void
    {
        $session = $this->readyForReview(counts: ['products' => 3]);
        FakeConnector::$existing = ['SKU-1'];
        foreach ([0, 1] as $i) {
            FakeConnector::$data['products'][$i]['note'] = 'A note.';
        }
        FakeConnector::$data['products'][1]['sku'] = null;

        $this->post(route('wizard.dryrun', $session));
        $records = $session->runs()->where('mode', 'dry_run')->firstOrFail()->records()->orderBy('id')->pluck('message', 'status');

        $this->assertSame('A product with this SKU already exists.', $records['skipped_duplicate']);
        $this->assertStringContainsString('has no SKU', $records['failed']);
    }

    // ── Variants created together ────────────────────────────────────────

    /** A product with variants, as a source reports them. */
    private function hoodie(array $skus = ['H-S', 'H-M', 'H-L'], ?int $size = null): array
    {
        $sizes = ['S', 'M', 'L', 'XL'];
        $rows = [];
        foreach ($skus as $i => $sku) {
            $rows[] = ['source_ref' => "h{$i}", 'sku' => $sku, 'name' => 'Hoodie - '.$sizes[$i], 'price' => 40.0, 'variant' => $sizes[$i],
                'note' => \App\Connectors\Support\Variants::NOTE,
                'group' => \App\Connectors\Support\Variants::group('x:1', 'Hoodie', $size ?? count($skus), ['Size' => $sizes[$i]])];
        }

        return $rows;
    }

    private function sessionWith(array $products, int $count): SyncSession
    {
        $session = $this->sessionAtStep6();
        FakeConnector::$data = ['products' => $products];
        $this->select($session, ['products' => $count])->assertRedirect(route('wizard.step', [$session, 6]));

        return $session->fresh();
    }

    private function messages(SyncSession $session, string $mode): array
    {
        return $session->runs()->where('mode', $mode)->firstOrFail()->records()->orderBy('id')->pluck('message', 'match_key')->all();
    }

    public function test_the_variants_of_a_new_product_are_created_together(): void
    {
        $mug = ['source_ref' => 'm', 'sku' => 'MUG', 'name' => 'Mug', 'price' => 9.0];
        $session = $this->sessionWith([$mug, ...$this->hoodie()], 4);

        $this->post(route('wizard.dryrun', $session));
        $this->assertSame(\App\Connectors\Support\Variants::NOTE_GROUPED, $this->messages($session, 'dry_run')['H-M']);
        $this->assertNull($this->messages($session, 'dry_run')['MUG']);
        $this->assertSame([], FakeConnector::$groupCreated, 'a dry run creates nothing');

        $this->post(route('wizard.run', $session));
        $this->assertSame([['H-S', 'H-M', 'H-L']], FakeConnector::$groupCreated, 'one call for the whole product');
        $this->assertSame(['MUG'], array_map(fn ($c) => $c['record']['sku'], FakeConnector::$created), 'only the ordinary product is created on its own');

        $live = $session->runs()->where('mode', 'live')->firstOrFail();
        $this->assertSame([4, 4, 0, 0], [$live->total, $live->created, $live->skipped, $live->failed]);
        $this->assertSame('grp-H-S', $live->records()->where('match_key', 'H-S')->value('target_ref'));
        $this->get(route('wizard.step', [$session, 7]))->assertOk()->assertSee('3 records')->assertSee('together with the other variants');
    }

    public function test_when_some_variants_already_exist_the_new_ones_are_created_alone(): void
    {
        FakeConnector::$existing = ['H-M'];
        $session = $this->sessionWith($this->hoodie(), 3);

        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));

        $this->assertSame([], FakeConnector::$groupCreated);
        $this->assertSame(['H-S', 'H-L'], array_map(fn ($c) => $c['record']['sku'], FakeConnector::$created));
        $this->assertSame(\App\Connectors\Support\Variants::NOTE_PARTLY_THERE, $this->messages($session, 'live')['H-S']);
    }

    public function test_a_target_that_cannot_group_these_variants_gets_them_one_by_one_with_the_reason(): void
    {
        FakeConnector::$groupProblem = 'it allows only 3 options.';
        $session = $this->sessionWith($this->hoodie(), 3);

        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));

        $this->assertSame([], FakeConnector::$groupCreated);
        $this->assertCount(3, FakeConnector::$created);
        $this->assertStringContainsString('it allows only 3 options.', $this->messages($session, 'live')['H-S']);
    }

    public function test_a_variant_without_a_sku_fails_alone_and_the_rest_are_still_grouped(): void
    {
        $session = $this->sessionWith($this->hoodie(['H-S', null, 'H-L']), 3);

        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));

        $this->assertSame([['H-S', 'H-L']], FakeConnector::$groupCreated);
        $live = $session->runs()->where('mode', 'live')->firstOrFail();
        $this->assertSame([3, 2, 0, 1], [$live->total, $live->created, $live->skipped, $live->failed]);
        $this->assertStringContainsString('This variant has no SKU', (string) $live->records()->where('status', 'failed')->value('message'));
    }

    public function test_a_variant_the_platform_refuses_fails_without_failing_the_others(): void
    {
        FakeConnector::$failSkus = ['H-M'];
        $session = $this->sessionWith($this->hoodie(), 3);

        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));

        $live = $session->runs()->where('mode', 'live')->firstOrFail();
        $this->assertSame([3, 2, 0, 1], [$live->total, $live->created, $live->skipped, $live->failed]);
        $this->assertSame('The platform refused this variant.', $live->records()->where('status', 'failed')->value('message'));
    }

    public function test_a_product_the_limit_would_cut_in_half_waits_for_a_bigger_run(): void
    {
        $products = [
            ['source_ref' => 'a', 'sku' => 'A', 'name' => 'A', 'price' => 1.0],
            ['source_ref' => 'b', 'sku' => 'B', 'name' => 'B', 'price' => 1.0],
            ...$this->hoodie(),
        ];
        $session = $this->sessionWith($products, 4);   // room for two plain products and two of the three variants

        $this->post(route('wizard.dryrun', $session));
        $dry = $session->runs()->where('mode', 'dry_run')->firstOrFail();
        $this->assertSame(2, $dry->total, 'only what will really be moved is counted');
        $this->assertSame(['would_create', 'would_create', 'deferred', 'deferred'], $dry->records()->orderBy('id')->pluck('status')->all());

        $this->get(route('wizard.step', [$session, 6]))->assertOk()->assertSee('2 left for a bigger run')->assertSee('stay together');

        $this->post(route('wizard.run', $session));
        $this->assertSame([], FakeConnector::$groupCreated);
        $this->assertSame(['A', 'B'], array_map(fn ($c) => $c['record']['sku'], FakeConnector::$created));
        $this->assertStringContainsString('Left for a bigger run', $this->get(route('wizard.report', $session))->getContent());
    }

    public function test_a_product_bigger_than_the_whole_limit_goes_in_on_its_own(): void
    {
        $session = $this->sessionWith($this->hoodie(), 2);   // three variants, room for two

        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));

        $this->assertSame([], FakeConnector::$groupCreated);
        $this->assertSame(['H-S', 'H-M'], array_map(fn ($c) => $c['record']['sku'], FakeConnector::$created));
        $this->assertSame(\App\Connectors\Support\Variants::NOTE_ALONE, $this->messages($session, 'live')['H-S']);
    }

    public function test_variants_the_source_did_not_return_in_full_go_in_on_their_own(): void
    {
        // The source says the product has 5 variants but returned 3, and the page was not full: nothing was cut off.
        $keep = new \ReflectionMethod(\App\Services\SyncEngine::class, 'keepProductsWhole');
        [$kept, $left] = $keep->invoke(app(\App\Services\SyncEngine::class), $this->hoodie(size: 5), 10);

        $this->assertSame([], $left, 'they are not left for later: a bigger run would not bring the missing ones');
        $this->assertCount(3, $kept);
        $this->assertArrayNotHasKey('group', $kept[0]);
        $this->assertSame(\App\Connectors\Support\Variants::NOTE_ALONE, $kept[0]['note']);

        // A full page that cuts a product that would fit (4 variants, limit 4) defers it instead.
        $page = [['source_ref' => 'm', 'sku' => 'MUG', 'name' => 'Mug', 'price' => 9.0], ...$this->hoodie(size: 4)];
        [$kept, $left] = $keep->invoke(app(\App\Services\SyncEngine::class), $page, 4);
        $this->assertSame(['MUG'], array_column($kept, 'sku'));
        $this->assertSame(['H-S', 'H-M', 'H-L'], array_column($left, 'sku'));
    }

    public function test_the_real_run_is_refused_without_a_dry_run_or_after_the_choices_change(): void
    {
        $session = $this->readyForReview();

        $this->post(route('wizard.run', $session))->assertSessionHas('connect_error');
        $this->assertSame(0, $session->runs()->where('mode', 'live')->count());
        $this->assertSame([], FakeConnector::$created);

        $this->post(route('wizard.dryrun', $session));
        $this->select($session->fresh(), ['products' => 5]); // changed their mind: the dry run no longer applies
        $this->post(route('wizard.run', $session))->assertSessionHas('connect_error');
        $this->assertSame([], FakeConnector::$created);
    }

    public function test_real_run_creates_only_new_records_and_reports_failures(): void
    {
        $session = $this->readyForReview(counts: ['products' => 4]);
        FakeConnector::$existing = ['SKU-1'];
        FakeConnector::$failSkus = ['SKU-3'];

        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session)); // the queue is "sync" in tests, so it runs now

        $skus = array_map(fn ($c) => $c['record']['sku'], FakeConnector::$created);
        $this->assertSame(['SKU-2', 'SKU-4'], $skus, 'SKU-1 existed, SKU-3 failed, the rest were created');

        $run = $session->runs()->where('mode', 'live')->firstOrFail();
        $this->assertSame([4, 2, 1, 1], [$run->total, $run->created, $run->skipped, $run->failed]);
        $this->assertSame('completed', $run->status);
        $this->assertSame('The platform refused this record.', $run->records()->where('status', 'failed')->value('message'));

        $this->assertSame(7, $session->fresh()->current_step);
        $this->assertSame('engaged', $this->lead->fresh()->status);

        $this->get(route('wizard.step', [$session, 7]))->assertOk()
            ->assertSee('already existed')->assertSee('The platform refused this record.');
        $this->get(route('wizard.step', [$session, 6]))->assertRedirect(route('wizard.step', [$session, 7]));
    }

    public function test_after_a_finished_run_a_new_choice_can_be_reviewed_and_run(): void
    {
        FakeConnector::reset();
        $session = $this->readyForReview(counts: ['products' => 2]);
        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));
        $this->assertSame(7, $session->fresh()->current_step);

        // "Move more records": the SKUs from the first run now exist, and more is chosen this time.
        FakeConnector::$existing = ['SKU-1', 'SKU-2'];
        $this->select($session->fresh(), ['products' => 3])->assertRedirect(route('wizard.step', [$session, 6]));

        // The Review page for the NEW choice, not a jump back to the old results, and none of the old check's numbers.
        $this->get(route('wizard.step', [$session, 6]))->assertOk()->assertSee('Run a dry run')
            ->assertDontSee('would be created')->assertDontSee('already exist (skipped)')
            ->assertSee('3 products');
        $this->post(route('wizard.dryrun', $session))->assertRedirect(route('wizard.step', [$session, 6]));
        $this->get(route('wizard.step', [$session, 6]))->assertOk()->assertSee('Run the transfer');
        $created = count(FakeConnector::$created);
        $this->post(route('wizard.run', $session))->assertSessionHasNoErrors();
        $this->assertSame($created + 1, count(FakeConnector::$created), 'only the new record is created');

        // Once the new run has finished, Review leads to the results again.
        $this->get(route('wizard.step', [$session, 6]))->assertRedirect(route('wizard.step', [$session, 7]));

        // The results are about this transfer only; the report keeps both.
        $this->assertSame([1, 2], $session->runs()->where('mode', 'live')->orderBy('id')->pluck('round')->all());
        $html = $this->get(route('wizard.step', [$session, 7]))->assertOk()
            ->assertSee('This shows your latest transfer. The earlier one is in the report')->getContent();
        $this->assertSame(1, substr_count($html, '<table'), 'one table, for the latest transfer');
        $csv = $this->get(route('wizard.report', $session))->assertOk()->getContent();
        $this->assertCount(1 + 2 + 3, preg_split('/\R/', trim($csv)), 'heading, two rows from the first transfer and three from the second');
    }

    public function test_one_dry_run_allows_one_real_run_only(): void
    {
        $session = $this->readyForReview(counts: ['products' => 2]);
        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));
        $created = count(FakeConnector::$created);

        $this->post(route('wizard.run', $session))->assertSessionHas('connect_error');
        $this->assertCount($created, FakeConnector::$created);
    }

    public function test_the_flow_limit_stops_a_second_run_from_going_over(): void
    {
        app(WizardSettings::class)->save('free_limits', ['records_per_run' => 50, 'records_per_flow' => 6]);
        $session = $this->readyForReview(counts: ['products' => 4]);
        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));
        $this->assertCount(4, FakeConnector::$created);

        // 2 of the 6 remain. Asking for 3 is over the limit.
        $session = $session->fresh();
        $session->update(['status' => 'in_progress']);
        $this->select($session, ['products' => 3])->assertSessionHas('over_limit', ['total' => 3, 'cap' => 2]);
    }

    public function test_the_engine_enforces_the_limit_even_if_the_form_is_bypassed(): void
    {
        $session = $this->readyForReview(counts: ['products' => 4]);
        $session->forceFill(['selection' => ['counts' => ['products' => 999], 'dry_run_hash' => null]])->save();

        $this->expectExceptionMessage('more than the free limit');
        app(SyncEngine::class)->dryRun($session->fresh());
    }

    public function test_stock_is_accepted_for_products_the_same_transfer_creates(): void
    {
        $session = $this->readyForReview(['products', 'inventory'], ['products' => 3, 'inventory' => 3], ['warehouse' => 'w1']);

        $this->post(route('wizard.dryrun', $session));
        $inventory = $session->runs()->where('mode', 'dry_run')->where('entity', 'inventory')->firstOrFail();
        $this->assertSame([3, 3, 0, 0], [$inventory->total, $inventory->created, $inventory->skipped, $inventory->failed], 'the products do not exist yet but will');

        $this->post(route('wizard.run', $session));
        $entities = array_column(FakeConnector::$created, 'entity');
        $this->assertSame(['products', 'products', 'products', 'inventory', 'inventory', 'inventory'], $entities, 'products always go first');
        $this->assertSame(['warehouse' => 'w1'], FakeConnector::$created[3]['mapping']);
    }

    public function test_stock_for_a_product_that_will_not_exist_is_a_problem(): void
    {
        $session = $this->readyForReview(['inventory'], ['inventory' => 2], ['warehouse' => 'w1']);

        $this->post(route('wizard.dryrun', $session));

        $run = $session->runs()->where('mode', 'dry_run')->firstOrFail();
        $this->assertSame([2, 0, 0, 2], [$run->total, $run->created, $run->skipped, $run->failed]);
    }

    public function test_stock_lines_are_summed_per_sku(): void
    {
        FakeConnector::reset();
        $session = $this->readyForReview(['inventory'], ['inventory' => 3], ['warehouse' => 'w1']);
        FakeConnector::$data['inventory'] = [
            ['source_ref' => '1', 'sku' => 'SKU-1', 'name' => 'A', 'quantity' => 5],
            ['source_ref' => '2', 'sku' => 'sku-1', 'name' => 'A', 'quantity' => 7], // second location, same product
            ['source_ref' => '3', 'sku' => 'SKU-2', 'name' => 'B', 'quantity' => 1],
        ];
        FakeConnector::$existing = ['SKU-1', 'SKU-2'];

        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));

        $this->assertCount(2, FakeConnector::$created);
        $this->assertEquals(12, FakeConnector::$created[0]['record']['quantity']);
    }

    public function test_a_broken_connection_fails_the_run_with_a_readable_message(): void
    {
        $session = $this->readyForReview(counts: ['products' => 2]);
        $this->post(route('wizard.dryrun', $session));

        config(['connectors.platforms.shopify.connector' => 'App\\Nope\\Missing']);

        $this->post(route('wizard.run', $session));

        $run = $session->runs()->where('mode', 'live')->firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('not available', $run->error);
    }

    // ── Credentials ──────────────────────────────────────────────────────

    public function test_finishing_removes_the_stored_credentials(): void
    {
        $session = $this->readyForReview(counts: ['products' => 2]);
        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));

        $this->post(route('wizard.finish', $session))->assertRedirect();

        $fresh = $session->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertNull($fresh->source_credentials);
        $this->assertNull(DB::table('sync_sessions')->where('id', $session->id)->value('target_credentials'));
        $this->get(route('wizard.step', [$session, 7]))->assertOk()->assertSee('Start another sync');
        $this->get(route('wizard.step', [$session, 3]))->assertRedirect(route('wizard.step', [$session, 7]));
    }

    public function test_idle_credentials_are_purged_and_the_visitor_is_sent_back_to_reconnect(): void
    {
        $idle = $this->sessionAtStep6();
        $idle->forceFill(['last_activity_at' => now()->subHours(30)])->save();
        $fresh = SyncSession::create(['user_id' => $this->user->id, 'current_step' => 5, 'last_activity_at' => now()]);
        $fresh->forceFill(['source_credentials' => ['t' => 1], 'target_credentials' => ['t' => 1]])->save();
        $running = SyncSession::create(['user_id' => $this->user->id, 'current_step' => 6, 'last_activity_at' => now()->subHours(30)]);
        $running->forceFill(['source_credentials' => ['t' => 1], 'target_credentials' => ['t' => 1]])->save();
        SyncRun::create(['sync_session_id' => $running->id, 'entity' => 'products', 'mode' => 'live', 'status' => 'running']);

        $this->artisan('wizard:purge-credentials')->assertSuccessful();

        $this->assertNull($idle->fresh()->source_credentials);
        $this->assertSame(3, $idle->fresh()->current_step);
        $this->assertNull($idle->fresh()->source_verified_at);
        $this->assertNotNull($fresh->fresh()->source_credentials, 'active sessions keep theirs');
        $this->assertNotNull($running->fresh()->source_credentials, 'a running transfer keeps them until it ends');

        $this->get(route('wizard.step', [$idle, 4]))->assertRedirect(route('wizard.step', [$idle, 3]));
    }

    // ── Support and campaign plumbing ────────────────────────────────────

    public function test_engineer_help_emails_the_support_address_when_one_is_set(): void
    {
        app(WizardSettings::class)->save('lead_rules', ['routing' => ['support_email' => 'help@us.test']]);
        $session = $this->sessionAtStep6(step: 3);

        $this->post(route('wizard.help', $session));

        Mail::assertSent(SupportRequestMail::class, fn ($m) => $m->hasTo('help@us.test'));
    }

    public function test_a_campaign_link_is_remembered_and_stored_on_the_new_lead(): void
    {
        auth()->logout();
        $this->flushSession();
        User::query()->delete();
        Lead::query()->delete();
        SyncSession::query()->delete();

        $this->get('/sync?campaign=expo26')->assertOk();
        $this->post('/sync', [
            'source_platform_id' => Platform::where('slug', 'odoo')->value('id'),
            'target_platform_id' => Platform::where('slug', 'shopify')->value('id'),
            'entities' => ['products'],
        ]);
        $session = SyncSession::firstOrFail();
        $this->post(route('wizard.contact', $session), ['name' => 'N', 'email' => 'n@acme.test', 'company' => 'A', 'job_title' => 'CEO', 'action' => 'save_later']);

        $this->assertSame('expo26', Lead::where('email', 'n@acme.test')->value('campaign'));
    }


    private function orderRecords(int $n): array
    {
        return array_map(fn ($i) => [
            'source_ref' => (string) $i, 'reference' => "ORD-$i", 'date' => '2026-11-10 09:00:00', 'currency' => 'INR', 'total' => 100.0 * $i,
            'customer' => ['name' => "Buyer $i", 'email' => "b$i@acme.test"],
            'lines' => [['sku' => "SKU-$i", 'name' => "Product $i", 'quantity' => $i, 'price' => 100.0]],
        ], range(1, $n));
    }

    public function test_orders_follow_products_and_stock_and_are_previewed_by_number_and_customer(): void
    {
        FakeConnector::$data = [
            'products' => FakeConnector::products(2),
            'inventory' => [['source_ref' => '1', 'sku' => 'SKU-1', 'name' => 'P1', 'quantity' => 5]],
            'orders' => $this->orderRecords(3),
        ];
        $session = $this->sessionAtStep6(['orders', 'products', 'inventory']);   // the order they were ticked in does not matter

        $this->get(route('wizard.step', [$session, 5]))->assertOk()
            ->assertSee('3 available in Odoo')->assertSee('ORD-1')->assertSee('Buyer 2')->assertSee('INR 200.00');

        $this->select($session, ['products' => 2, 'inventory' => 1, 'orders' => 3], ['warehouse' => 'w1'])->assertRedirect(route('wizard.step', [$session, 6]));
        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));

        $this->assertSame(['products', 'products', 'inventory', 'orders', 'orders', 'orders'], array_column(FakeConnector::$created, 'entity'));
        $this->assertSame('ORD-1', FakeConnector::$created[3]['record']['reference']);

        $run = $session->runs()->where('mode', 'live')->where('entity', 'orders')->firstOrFail();
        $this->assertSame([3, 3, 0, 0], [$run->total, $run->created, $run->skipped, $run->failed]);
        $this->assertSame('ORD-1', $run->records()->orderBy('id')->value('match_key'));
        $this->get(route('wizard.step', [$session, 7]))->assertOk()->assertSee('Orders');
    }

    public function test_an_order_already_in_the_target_is_skipped_and_a_broken_one_is_reported(): void
    {
        $orders = $this->orderRecords(3);
        $orders[2]['lines'] = [];
        FakeConnector::$data = ['orders' => $orders];
        FakeConnector::$existing = ['ORD-1'];
        $session = $this->sessionAtStep6(['orders']);
        $this->select($session, ['orders' => 3])->assertRedirect(route('wizard.step', [$session, 6]));

        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));

        $this->assertSame(['ORD-2'], array_map(fn ($c) => $c['record']['reference'], FakeConnector::$created));
        $run = $session->runs()->where('mode', 'live')->firstOrFail();
        $this->assertSame([3, 1, 1, 1], [$run->total, $run->created, $run->skipped, $run->failed]);
        $this->assertSame('The order has no lines.', $run->records()->where('status', 'failed')->value('message'));
    }


    public function test_shipments_follow_orders_and_are_accepted_for_orders_the_same_transfer_creates(): void
    {
        FakeConnector::$data = [
            'orders' => $this->orderRecords(2),
            'fulfilment' => [
                ['source_ref' => '1', 'order_reference' => 'ORD-1', 'date' => '2026-11-12 08:00:00', 'tracking' => 'TRK1', 'carrier' => 'DHL'],
                ['source_ref' => '2', 'order_reference' => '', 'tracking' => null],
            ],
        ];
        $session = $this->sessionAtStep6(['fulfilment', 'orders']);

        $this->get(route('wizard.step', [$session, 5]))->assertOk()->assertSee('Order ORD-1')->assertSee('TRK1')->assertSee('DHL');
        $this->select($session, ['orders' => 2, 'fulfilment' => 2])->assertRedirect(route('wizard.step', [$session, 6]));

        $this->post(route('wizard.dryrun', $session));
        $this->post(route('wizard.run', $session));

        $this->assertSame(['orders', 'orders', 'fulfilment'], array_column(FakeConnector::$created, 'entity'), 'orders first, then the shipment');
        $run = $session->runs()->where('mode', 'live')->where('entity', 'fulfilment')->firstOrFail();
        $this->assertSame([2, 1, 0, 1], [$run->total, $run->created, $run->skipped, $run->failed]);
        $this->assertSame('This shipment is not linked to an order.', $run->records()->where('status', 'failed')->value('message'));
        $this->assertStringContainsString('Check the delivery', app(\App\Services\FixList::class)->suggest('This shipment is not linked to an order.', 'Odoo', 'Shopify'));
    }

    public function test_a_shipment_for_an_order_that_is_not_in_the_target_and_not_being_created_is_a_problem(): void
    {
        FakeConnector::$data = ['fulfilment' => [['source_ref' => '1', 'order_reference' => 'ORD-9', 'tracking' => null]]];
        $session = $this->sessionAtStep6(['fulfilment']);
        $this->select($session, ['fulfilment' => 1]);

        $this->post(route('wizard.dryrun', $session));

        $run = $session->runs()->where('mode', 'dry_run')->firstOrFail();
        $this->assertSame([1, 0, 0, 1], [$run->total, $run->created, $run->skipped, $run->failed]);
        $this->assertStringContainsString('Move the orders first', app(\App\Services\FixList::class)->suggest((string) $run->records()->value('message'), 'Odoo', 'Shopify'));
    }
}
