<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncRun;
use App\Models\SyncRunRecord;
use App\Models\SyncSession;
use App\Models\User;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The tables on the Results page: fifty rows a page, a search of their own, and page numbers. */
class ResultsPagingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    /** A finished sync with $counts records per kind of data: "Item 001" / SKU-001 and so on. */
    private function sync(array $counts): SyncSession
    {
        $user = User::create(['name' => 'Sam', 'email' => 'sam@acme.test']);
        $user->forceFill(['web_session_token' => 'tok'])->save();
        $lead = Lead::create(['user_id' => $user->id, 'name' => 'Sam', 'email' => $user->email, 'status' => 'new']);
        $session = SyncSession::create([
            'user_id' => $user->id, 'lead_id' => $lead->id,
            'source_platform_id' => Platform::where('slug', 'odoo')->value('id'), 'target_platform_id' => Platform::where('slug', 'shopify')->value('id'),
            'entities' => array_keys($counts), 'current_step' => 7, 'last_activity_at' => now(),
        ]);

        foreach ($counts as $entity => $n) {
            $run = SyncRun::create(['sync_session_id' => $session->id, 'entity' => $entity, 'mode' => 'live', 'status' => 'completed',
                'total' => $n, 'created' => $n, 'skipped' => 0, 'failed' => 0]);
            $prefix = $entity === 'products' ? 'Item' : 'Stock';
            foreach (range(1, $n) as $i) {
                $number = str_pad((string) $i, 3, '0', STR_PAD_LEFT);
                $run->records()->create(['source_ref' => (string) $i, 'match_key' => "SKU-$number", 'target_ref' => "gid://shopify/X/90$number",
                    'status' => SyncRunRecord::STATUS_CREATED, 'payload' => ['name' => "$prefix $number"]]);
            }
        }

        $this->actingAs($user)->withSession(['wizard_token' => 'tok', 'wizard_sessions' => [$session->uuid]]);

        return $session;
    }

    /** The record names shown in one table of the page. @return list<string> */
    private function names(SyncSession $session, string $entity, array $query = []): array
    {
        $html = $this->get(route('wizard.step', [$session, 7] + $query))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<section id="table-'.$entity.'".*?<\/section>/s', $html, $section), "the $entity table");
        preg_match_all('/<td class="px-4 py-3 font-semibold text-slate-900 sm:px-5">([^<]*)<\/td>/', $section[0], $cells);

        return $cells[1];
    }

    private function page(SyncSession $session, array $query = []): string
    {
        return $this->get(route('wizard.step', [$session, 7] + $query))->assertOk()->getContent();
    }

    public function test_a_short_table_has_no_search_or_page_numbers(): void
    {
        $session = $this->sync(['products' => 6]);

        $html = $this->page($session);

        $this->assertCount(6, $this->names($session, 'products'));
        $this->assertStringNotContainsString('role="search"', $html);
        $this->assertStringNotContainsString('aria-label="Pages of', $html);
    }

    public function test_a_search_box_appears_once_there_is_something_to_look_through(): void
    {
        $html = $this->page($this->sync(['products' => 11]));

        $this->assertStringContainsString('role="search"', $html);
        $this->assertStringNotContainsString('aria-label="Pages of', $html, 'eleven rows fit on one page');
    }

    public function test_long_tables_show_fifty_rows_a_page(): void
    {
        $session = $this->sync(['products' => 120]);

        $first = $this->names($session, 'products');
        $this->assertSame([50, 'Item 001', 'Item 050'], [count($first), $first[0], end($first)]);

        $second = $this->names($session, 'products', ['products_page' => 2]);
        $this->assertSame([50, 'Item 051'], [count($second), $second[0]]);

        $third = $this->names($session, 'products', ['products_page' => 3]);
        $this->assertSame([20, 'Item 101', 'Item 120'], [count($third), $third[0], end($third)]);

        $html = $this->page($session, ['products_page' => 2]);
        $this->assertStringContainsString('Showing 51&ndash;100 of 120', $html);
        $this->assertStringContainsString('aria-current="page">2<', $html);
        $this->assertStringContainsString('products_page=3#table-products', $html, 'the page links come back to the same table');
    }

    public function test_a_page_number_that_makes_no_sense_still_shows_rows(): void
    {
        $session = $this->sync(['products' => 60]);

        $this->assertSame('Item 051', $this->names($session, 'products', ['products_page' => 999])[0], 'past the end: the last page');
        foreach (['0', '-4', 'abc'] as $page) {
            $this->assertSame('Item 001', $this->names($session, 'products', ['products_page' => $page])[0], $page);
        }
        $this->get(route('wizard.step', [$session, 7]).'?products_page[]=2&products_q[]=x')->assertOk();
    }

    public function test_search_finds_by_name_sku_or_new_id_whatever_the_capitals(): void
    {
        $session = $this->sync(['products' => 80]);

        $this->assertSame(['Item 072'], $this->names($session, 'products', ['products_q' => 'ITEM 072']));
        $this->assertSame(['Item 007'], $this->names($session, 'products', ['products_q' => 'sku-007']));
        $this->assertSame(['Item 033'], $this->names($session, 'products', ['products_q' => '90033']));
        $this->assertCount(10, $this->names($session, 'products', ['products_q' => 'item 01']));   // 010 to 019

        $html = $this->page($session, ['products_q' => 'item 07']);
        $this->assertStringContainsString('Showing 1&ndash;10 of 10 matching (of 80)', $html);
        $this->assertStringContainsString('>Clear</a>', $html);
        $this->assertStringContainsString('value="item 07"', $html);
    }

    public function test_search_results_have_pages_too_and_keep_the_search(): void
    {
        $session = $this->sync(['products' => 150]);

        $this->assertCount(50, $this->names($session, 'products', ['products_q' => 'item 0']));   // 001 to 099
        $this->assertCount(49, $this->names($session, 'products', ['products_q' => 'item 0', 'products_page' => 2]));
        $this->assertStringContainsString('products_q=item%200&amp;products_page=2', $this->page($session, ['products_q' => 'item 0']));
    }

    public function test_percent_underscore_and_quotes_are_ordinary_characters(): void
    {
        $session = $this->sync(['products' => 12]);
        $session->runs()->first()->records()->where('match_key', 'SKU-001')->first()->update(['payload' => ['name' => '50% off_now! "deal"']]);

        foreach (['50%', 'off_now', 'now!', '"deal"'] as $term) {
            $this->assertCount(1, $this->names($session, 'products', ['products_q' => $term]), $term);
        }
        foreach (['%%', '_______', "' OR 1=1 --"] as $term) {
            $this->assertCount(0, $this->names($session, 'products', ['products_q' => $term]), $term);
        }
        $this->assertStringContainsString('No products match', $this->page($session, ['products_q' => 'nothing like it']));
    }

    public function test_each_table_keeps_its_own_page_and_search(): void
    {
        $session = $this->sync(['products' => 70, 'inventory' => 70]);
        $query = ['products_page' => 2, 'inventory_q' => 'stock 00'];

        $this->assertSame('Item 051', $this->names($session, 'products', $query)[0]);
        $this->assertCount(9, $this->names($session, 'inventory', $query));

        // Searching the stock keeps the products on page 2: the page is carried along in the search form.
        $this->assertStringContainsString('name="products_page" value="2"', $this->page($session, $query));
        $this->assertSame('Stock 001', $this->names($session, 'inventory', ['products_page' => 2])[0], 'products paging leaves stock on its first page');
    }

    public function test_the_search_never_shows_another_syncs_records(): void
    {
        $session = $this->sync(['products' => 12]);
        $other = SyncSession::create(['current_step' => 7]);
        SyncRun::create(['sync_session_id' => $other->id, 'entity' => 'products', 'mode' => 'live', 'status' => 'completed', 'total' => 1, 'created' => 1, 'skipped' => 0, 'failed' => 0])
            ->records()->create(['source_ref' => '1', 'match_key' => 'SECRET-SKU', 'status' => 'created', 'payload' => ['name' => 'Someone else item']]);

        $this->assertSame([], $this->names($session, 'products', ['products_q' => 'secret']));
        $this->assertSame([], $this->names($session, 'products', ['products_q' => 'someone']));
    }

    public function test_the_report_still_has_every_row_whatever_is_on_screen(): void
    {
        $session = $this->sync(['products' => 120]);

        $csv = $this->get(route('wizard.report', $session).'?products_q=item+007&products_page=3')->assertOk()->getContent();

        $this->assertCount(1 + 120, preg_split('/\R/', trim($csv)));
    }
}
