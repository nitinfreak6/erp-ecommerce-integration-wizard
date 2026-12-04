<?php

namespace Tests\Feature;

use App\Mail\ResultsReportMail;
use App\Mail\SalesRequestMail;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncRun;
use App\Models\SyncRunRecord;
use App\Models\SyncSession;
use App\Models\User;
use App\Services\FixList;
use App\Services\WizardSettings;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class StepEightTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
        Mail::fake();

        $this->user = User::create(['name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'job_title' => 'COO']);
        $this->user->forceFill(['email_verified_at' => now(), 'web_session_token' => 'tok'])->save();
        $this->lead = Lead::create(['user_id' => $this->user->id, 'name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'status' => 'engaged']);
    }

    /** A finished sync whose real runs are given as entity => [status, message, name, key]. */
    private function finishedSync(array $records, string $status = 'in_progress', int $step = 7): SyncSession
    {
        $session = SyncSession::create([
            'user_id' => $this->user->id, 'lead_id' => $this->lead->id,
            'source_platform_id' => Platform::where('slug', 'odoo')->value('id'),
            'target_platform_id' => Platform::where('slug', 'shopify')->value('id'),
            'entities' => array_keys($records), 'current_step' => $step, 'status' => $status, 'last_activity_at' => now(),
        ]);

        foreach ($records as $entity => $rows) {
            $run = SyncRun::create([
                'sync_session_id' => $session->id, 'entity' => $entity, 'mode' => 'live', 'status' => 'completed', 'total' => count($rows),
                'created' => count(array_filter($rows, fn ($r) => $r[0] === 'created')),
                'skipped' => count(array_filter($rows, fn ($r) => $r[0] === 'skipped_duplicate')),
                'failed' => count(array_filter($rows, fn ($r) => $r[0] === 'failed')),
            ]);
            foreach ($rows as $i => [$st, $message, $name, $key]) {
                $run->records()->create(['source_ref' => (string) $i, 'match_key' => $key, 'target_ref' => $st === 'created' ? "t$i" : null,
                    'status' => $st, 'message' => $message, 'payload' => ['name' => $name]]);
            }
        }

        $this->actingAs($this->user)->withSession(['wizard_token' => 'tok', 'wizard_sessions' => [$session->uuid]]);

        return $session;
    }

    private function mixed(): array
    {
        return [
            'products' => [
                ['created', null, 'Mug', 'MUG-1'],
                ['skipped_duplicate', 'A product with this SKU already exists.', 'Poster', 'POST-1'],
                ['failed', 'The product has no SKU, so we cannot tell whether it already exists.', 'Candle', ''],
                ['failed', 'Shopify said: Title is too long', 'Long one', 'LONG-1'],
            ],
            'orders' => [['created', null, 'Order #1', '#1']],
        ];
    }

    // ── The page ─────────────────────────────────────────────────────────

    public function test_the_results_page_summarises_and_lists_what_to_fix_with_what_to_do(): void
    {
        $session = $this->finishedSync($this->mixed());

        $this->get(route('wizard.step', [$session, 7]))->assertOk()
            ->assertSee('2 moved, 2 records need attention')
            ->assertSee('What to fix')
            ->assertSee('1 of your products needs attention', false)->assertSee('Candle')->assertSee('The product has no SKU')
            ->assertSee('Give it a SKU in Odoo')
            ->assertSee('Shopify turned this record down')
            ->assertSee('ID in Shopify')->assertSee('Already existed')->assertSee('Created')
            ->assertSee('Download the report')->assertSee('Email it to sam@acme.test')
            ->assertSee('Book a call')->assertSee('Get a quote')
            ->assertSee('Fix and run again');
    }

    public function test_the_results_page_lists_every_record_with_its_key_result_and_new_id(): void
    {
        $session = $this->finishedSync($this->mixed());
        $run = $session->runs()->where('entity', 'products')->firstOrFail();
        $run->records()->where('match_key', 'MUG-1')->update(['target_ref' => 'gid://shopify/Product/9876543210']);

        $html = $this->get(route('wizard.step', [$session, 7]))->assertOk()
            ->assertSee('Mug')->assertSee('MUG-1')->assertSee('Poster')->assertSee('POST-1')
            ->assertSee('Order #1')
            ->assertSee('9876543210')->getContent();

        $this->assertStringNotContainsString('gid://shopify/Product/9876543210', $html, 'only the short id is shown');
        $this->assertSame(2, substr_count($html, '<table'), 'one table for products and one for orders');
    }

    public function test_each_record_shows_the_id_it_came_from_beside_the_id_it_was_moved_to(): void
    {
        $session = $this->finishedSync(['products' => [['created', null, 'Mug', 'MUG-1'], ['skipped_duplicate', 'exists', 'Cup', 'CUP-1']]]);
        $records = $session->runs()->firstOrFail()->records();
        (clone $records)->where('match_key', 'MUG-1')->update(['source_ref' => 'gid://shopify/ProductVariant/1111111', 'target_ref' => '2222222']);
        (clone $records)->where('match_key', 'CUP-1')->update(['source_ref' => '3333333|Main Warehouse']);

        $this->get(route('wizard.step', [$session, 7]))->assertOk()
            ->assertSeeInOrder(['ID in Odoo', 'ID in Shopify', 'Mug', '1111111', '2222222', 'Cup', '3333333'])
            ->assertDontSee('Main Warehouse')->assertDontSee('ProductVariant');

        $this->get(route('wizard.step', [$session, 7]).'?products_q=3333333')->assertOk()->assertSee('CUP-1')->assertDontSee('MUG-1');
    }

    public function test_the_source_id_drops_what_a_connector_added_to_it(): void
    {
        foreach (['12' => '12', 'kit:45' => '45', '8f0c-11|Main Warehouse' => '8f0c-11', 'gid://shopify/Order/900' => '900', '' => ''] as $ref => $shown) {
            $this->assertSame($shown, (new SyncRunRecord(['source_ref' => (string) $ref]))->sourceId());
        }
    }

    public function test_stock_shows_its_quantity(): void
    {
        $session = $this->finishedSync(['inventory' => [['created', null, 'Mug', 'MUG-1']]]);
        $session->runs()->firstOrFail()->records()->update(['payload' => ['name' => 'Mug', 'quantity' => 12.0]]);

        $this->get(route('wizard.step', [$session, 7]))->assertOk()->assertSee('Quantity')->assertSee('>12<', false);
    }

    public function test_identical_problems_are_grouped_into_one_entry_with_the_names(): void
    {
        $rows = [];
        for ($i = 1; $i <= 9; $i++) {
            $rows[] = ['failed', 'The product has no SKU, so we cannot tell whether it already exists.', "Item $i", ''];
        }
        $rows[] = ['failed', 'Shopify said: Title is too long', 'Long one', 'L'];
        $session = $this->finishedSync(['products' => $rows]);

        $page = $this->get(route('wizard.step', [$session, 7]))->assertOk();

        $page->assertSee('9 of your products need attention', false)->assertSee('1 of your products needs attention', false)
            ->assertSee('Item 1, Item 2, Item 3, Item 4, Item 5, Item 6')->assertSee('and 3 more (all in the report)')
            ->assertDontSee('Item 7,');
        $this->assertSame(1, substr_count($page->getContent(), 'What to do:') - 1, 'one instruction per kind of problem');
    }

    public function test_a_clean_run_celebrates_and_has_no_fix_list(): void
    {
        $session = $this->finishedSync(['products' => [['created', null, 'Mug', 'M'], ['created', null, 'Cup', 'C']]]);

        $this->get(route('wizard.step', [$session, 7]))->assertOk()
            ->assertSee('All done. 2 records moved to Shopify.')->assertDontSee('What to fix')->assertSee('Move more records');
    }

    public function test_a_run_where_everything_already_existed_says_so(): void
    {
        $session = $this->finishedSync(['products' => [['skipped_duplicate', 'exists', 'Mug', 'M']]]);

        $this->get(route('wizard.step', [$session, 7]))->assertOk()->assertSee('Everything already existed in Shopify');
    }

    public function test_a_run_that_failed_as_a_whole_appears_in_the_fix_list(): void
    {
        $session = $this->finishedSync(['products' => [['created', null, 'Mug', 'M']]]);
        SyncRun::create(['sync_session_id' => $session->id, 'entity' => 'orders', 'mode' => 'live', 'status' => 'failed', 'error' => 'Shopify has not approved this app to work with orders yet.']);

        $this->get(route('wizard.step', [$session, 7]))->assertOk()
            ->assertSee('All Orders')->assertSee('has not approved this app')->assertSee('1 moved, 1 record needs attention');
    }

    public function test_the_page_is_for_the_owner_only_and_only_once_a_transfer_ran(): void
    {
        $session = $this->finishedSync($this->mixed());
        auth()->logout();
        $this->flushSession();
        $this->get(route('wizard.step', [$session, 7]))->assertNotFound();
        $this->get(route('wizard.report', $session))->assertNotFound();
        $this->post(route('wizard.report.email', $session))->assertNotFound();
        $this->post(route('wizard.sales', $session), ['type' => 'quote'])->assertNotFound();
    }

    // ── The report ───────────────────────────────────────────────────────

    public function test_the_report_is_a_csv_with_every_record_and_how_to_fix_the_failures(): void
    {
        $session = $this->finishedSync($this->mixed());

        $response = $this->get(route('wizard.report', $session))->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="sync-report-', $response->headers->get('Content-Disposition'));

        $rows = array_map('str_getcsv', array_filter(explode("\n", $response->getContent())));
        $this->assertSame(['Data', 'Record', 'Key', 'Status', 'Details', 'How to fix', 'ID in Odoo', 'ID in Shopify'], $rows[0]);
        $this->assertCount(1 + 5, $rows, 'a header and one row per record');
        $this->assertSame(['Products', 'Mug', 'MUG-1', 'Created', '', '', '0', 't0'], $rows[1]);
        $this->assertSame(['2', ''], array_slice($rows[3], 6), 'a record that did not move still shows where it came from');
        $this->assertSame('Already existed', $rows[2][3]);
        $this->assertSame('Needs attention', $rows[3][3]);
        $this->assertStringContainsString('Give it a SKU in Odoo', $rows[3][5]);
    }

    public function test_long_ids_and_codes_with_leading_zeros_survive_a_spreadsheet(): void
    {
        $session = $this->finishedSync(['products' => [
            ['created', null, 'Long id', '0012345'],
            ['created', null, 'Plain', 'MUG-1'],
            ['created', null, 'Barcode as key', '4006381333931'],
            ['created', null, 'Short number', '12345'],
        ]]);
        $first = $session->runs()->first()->records()->orderBy('id')->first();
        $first->update(['source_ref' => '68662850912367', 'target_ref' => '15869683925103']);

        $csv = $this->get(route('wizard.report', $session))->getContent();

        // Read the file the way a spreadsheet does: the cells, after the CSV quoting is undone.
        $rows = array_map('str_getcsv', array_filter(explode("\n", $csv)));

        // Excel would show 1.58699E+13 and 123. Written as ="..." it keeps every digit.
        $this->assertSame('="0012345"', $rows[1][2], 'leading zeros kept');
        $this->assertSame('="68662850912367"', $rows[1][6], 'the id it came from keeps all its digits');
        $this->assertSame('="15869683925103"', $rows[1][7], 'a long Shopify id keeps all its digits');
        $this->assertSame('="4006381333931"', $rows[3][2], 'a barcode used as a key too');
        $this->assertSame('12345', $rows[4][2], 'an ordinary short number is left as it is');
        $this->assertSame('MUG-1', $rows[2][2]);
        $this->assertSame('t1', $rows[2][7], 'an ordinary id is left as it is');
    }

    public function test_spreadsheet_formulas_from_other_systems_are_neutralised(): void
    {
        $session = $this->finishedSync(['products' => [
            ['failed', '=HYPERLINK("http://evil.test")', '=cmd|calc', '+1'],
            ['created', null, '@SUM(1)', '-5'],
            ['created', null, 'Normal name', 'OK-1'],
        ]]);

        $csv = $this->get(route('wizard.report', $session))->getContent();

        $this->assertStringContainsString("'=cmd|calc", $csv);
        $this->assertStringContainsString("'@SUM(1)", $csv);
        $this->assertStringContainsString("'+1", $csv);
        $this->assertStringContainsString("'-5", $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('Normal name', $csv);
        $this->assertStringNotContainsString(',=cmd', $csv, 'no cell starts with an equals sign');
    }

    public function test_the_report_is_still_available_after_finishing_and_removing_credentials(): void
    {
        $session = $this->finishedSync($this->mixed());
        $this->post(route('wizard.finish', $session))->assertRedirect();

        $this->get(route('wizard.report', $session))->assertOk();
        $this->get(route('wizard.step', [$session, 7]))->assertOk()->assertSee('Start another sync')->assertSee('Download the report');
    }

    public function test_the_report_can_be_emailed_with_the_csv_attached(): void
    {
        $session = $this->finishedSync($this->mixed());

        $this->post(route('wizard.report.email', $session))->assertSessionHas('status');

        Mail::assertSent(ResultsReportMail::class, function (ResultsReportMail $mail) {
            $this->assertTrue($mail->hasTo('sam@acme.test'));
            $this->assertSame(['created' => 2, 'updated' => 0, 'skipped' => 1, 'failed' => 2, 'total' => 5, 'failed_runs' => 0], $mail->totals);
            $this->assertCount(2, $mail->fixList);
            $this->assertSame(['Candle'], $mail->fixList[0]['records']);
            $attachments = $mail->attachments();
            $this->assertCount(1, $attachments);
            $got = null;
            $attachments[0]->attachWith(fn () => null, function ($data, $attachment) use (&$got) {
                $got = ['csv' => $data(), 'as' => $attachment->as, 'mime' => $attachment->mime];
            });
            $this->assertSame('sync-report.csv', $got['as']);
            $this->assertSame('text/csv', $got['mime']);
            $this->assertStringContainsString('Candle', $got['csv']);
            $this->assertStringContainsString('How to fix', $got['csv']);
            $html = $mail->render();
            $this->assertStringContainsString('Candle', $html);
            $this->assertStringContainsString('/resume/', $html, 'a signed link back to the results');

            return true;
        });
    }

    // ── Fix suggestions ──────────────────────────────────────────────────

    public function test_each_known_problem_gets_a_plain_instruction(): void
    {
        $fix = fn (string $msg) => app(FixList::class)->suggest($msg, 'Odoo', 'Shopify');

        $this->assertStringContainsString('Give it a SKU in Odoo', $fix('The product has no SKU, so we cannot tell'));
        $this->assertStringContainsString('Give it a name in Odoo', $fix('The product has no name.'));
        $this->assertStringContainsString('order a number', str_replace('the order a number', 'order a number', $fix('The order has no order number, so we cannot')));
        $this->assertStringContainsString('Add its items in Odoo', $fix('The order has no lines.'));
        $this->assertStringContainsString('Shopify only accepts whole-number', $fix('This platform only accepts whole-number quantities.'));
        $this->assertStringContainsString('Move the products first', $fix('No product with this SKU exists in Shopify. Transfer products first.'));
        $this->assertStringContainsString('inventory tracking', $fix('Shopify is not tracking inventory for this product.'));
        $this->assertStringContainsString('Stock cannot be negative', $fix('The quantity is missing or negative.'));
        $this->assertStringContainsString('turned this record down', $fix('WooCommerce said: Something odd'));
        $this->assertStringContainsString('Anything already moved is skipped', $fix('Something nobody has seen before'));
    }

    // ── Book a call and get a quote ──────────────────────────────────────

    public function test_asking_for_a_quote_flags_the_lead_and_tells_sales_once(): void
    {
        app(WizardSettings::class)->save('lead_rules', ['routing' => ['sales_email' => 'sales@us.test']]);
        $session = $this->finishedSync($this->mixed());

        $this->post(route('wizard.sales', $session), ['type' => 'quote'])->assertSessionHas('status');
        $this->post(route('wizard.sales', $session), ['type' => 'quote']);   // a second click

        $this->assertSame('quote_requested', $this->lead->fresh()->status);
        Mail::assertSent(SalesRequestMail::class, 1);
        Mail::assertSent(SalesRequestMail::class, fn ($m) => $m->hasTo('sales@us.test') && $m->type === 'quote');
        $this->get(route('wizard.step', [$session, 7]))->assertSee('Quote requested');
    }

    public function test_booking_a_call_goes_to_the_admins_booking_page_and_still_notifies_sales(): void
    {
        app(WizardSettings::class)->save('lead_rules', ['routing' => ['sales_email' => 'sales@us.test', 'booking_url' => 'https://cal.example.com/us/30min']]);
        $session = $this->finishedSync($this->mixed());

        $this->post(route('wizard.sales', $session), ['type' => 'call'])->assertRedirect('https://cal.example.com/us/30min');

        $this->assertSame('call_requested', $this->lead->fresh()->status);
        Mail::assertSent(SalesRequestMail::class, fn ($m) => $m->type === 'call');
    }

    public function test_without_a_booking_link_a_call_request_just_thanks_the_visitor(): void
    {
        $session = $this->finishedSync($this->mixed());

        $this->post(route('wizard.sales', $session), ['type' => 'call'])->assertRedirect()->assertSessionHas('status', 'Thanks. We will be in touch to arrange a call.');
        $this->assertSame('call_requested', $this->lead->fresh()->status);
        Mail::assertNothingSent();   // no sales address is set either
    }

    public function test_a_booking_link_that_is_not_a_web_address_is_never_followed(): void
    {
        app(WizardSettings::class)->save('lead_rules', ['routing' => ['booking_url' => 'javascript:alert(1)']]);
        $session = $this->finishedSync($this->mixed());

        $response = $this->post(route('wizard.sales', $session), ['type' => 'call']);

        $this->assertStringNotContainsString('javascript', (string) $response->headers->get('Location'));
        $this->assertSame('call_requested', $this->lead->fresh()->status);
    }

    public function test_asking_for_sales_never_downgrades_a_converted_or_support_lead(): void
    {
        $session = $this->finishedSync($this->mixed());
        $this->lead->update(['status' => 'converted']);

        $this->post(route('wizard.sales', $session), ['type' => 'quote']);

        $this->assertSame('converted', $this->lead->fresh()->status);
    }

    public function test_only_quote_and_call_are_valid_requests(): void
    {
        $session = $this->finishedSync($this->mixed());

        $this->post(route('wizard.sales', $session), ['type' => 'refund'])->assertSessionHasErrors('type');
        $this->post(route('wizard.sales', $session), [])->assertSessionHasErrors('type');
        $this->assertSame('engaged', $this->lead->fresh()->status);
    }

    public function test_none_of_this_is_available_before_step_eight(): void
    {
        $session = $this->finishedSync($this->mixed(), step: 6);

        $this->get(route('wizard.report', $session))->assertNotFound();
        $this->post(route('wizard.sales', $session), ['type' => 'quote'])->assertNotFound();
        $this->post(route('wizard.report.email', $session))->assertNotFound();
    }
}
