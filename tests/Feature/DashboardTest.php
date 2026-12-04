<?php

namespace Tests\Feature;

use App\Filament\Widgets\LeadStats;
use App\Filament\Widgets\RecentSyncs;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncRun;
use App\Models\SyncSession;
use App\Models\User;
use Database\Seeders\PlatformSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** The admin's first screen: lead counts and the latest syncs. */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);

        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.test']);
        $admin->role = User::ROLE_ADMIN;
        $admin->save();
        $this->actingAs($admin);
    }

    private function lead(array $over = [], int $daysAgo = 0): Lead
    {
        static $n = 0;
        $lead = Lead::create($over + ['name' => 'L', 'email' => 'lead'.(++$n).'@acme.test', 'status' => 'new']);
        $lead->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        return $lead;
    }

    /** @param list<array{0:string,1:string,2:int,3:int,4:int}> $runs mode, status, created, skipped, failed */
    private function sync(array $runs, array $over = [], ?string $email = null): SyncSession
    {
        static $n = 0;
        $user = User::create(['name' => 'Visitor '.(++$n), 'email' => $email ?? "v{$n}@acme.test"]);
        $session = SyncSession::create($over + [
            'user_id' => $user->id, 'source_platform_id' => Platform::where('slug', 'odoo')->value('id'),
            'target_platform_id' => Platform::where('slug', 'shopify')->value('id'), 'entities' => ['products'],
            'current_step' => 7, 'last_activity_at' => now(),
        ]);
        foreach ($runs as [$mode, $status, $created, $skipped, $failed]) {
            SyncRun::create(['sync_session_id' => $session->id, 'entity' => 'products', 'mode' => $mode, 'status' => $status,
                'total' => $created + $skipped + $failed, 'created' => $created, 'skipped' => $skipped, 'failed' => $failed]);
        }

        return $session->load('runs');
    }

    public function test_the_dashboard_shows_the_two_widgets_and_none_of_the_default_boxes(): void
    {
        $widgets = Filament::getPanel('admin')->getWidgets();

        $this->assertContains(LeadStats::class, $widgets);
        $this->assertContains(RecentSyncs::class, $widgets);
        $this->assertNotContains(\Filament\Widgets\AccountWidget::class, $widgets);
        $this->assertNotContains(\Filament\Widgets\FilamentInfoWidget::class, $widgets);
        $this->get('/admin')->assertOk();
    }

    public function test_it_counts_new_hot_and_quote_or_call_leads(): void
    {
        $this->lead(['temperature' => 'hot']);
        $this->lead(['temperature' => 'hot', 'status' => 'quote_requested'], daysAgo: 30);
        $this->lead(['temperature' => 'cold', 'status' => 'quote_requested']);
        $this->lead(['status' => 'call_requested'], daysAgo: 6);
        $this->lead([], daysAgo: 8);

        Livewire::test(LeadStats::class)
            ->assertSeeInOrder(['New leads', '3', 'In the last 7 days', '5 in total'])
            ->assertSeeInOrder(['Hot leads', '2'])
            ->assertSeeInOrder(['Quote or call requests', '3', '2 quote', '1 call']);
    }

    public function test_the_hot_leads_card_opens_the_list_filtered_to_hot(): void
    {
        Livewire::test(LeadStats::class)->assertSee('filters%5Btemperature%5D%5Bvalue%5D=hot', false);
    }

    public function test_recent_syncs_show_who_from_where_to_where_and_the_result(): void
    {
        $done = $this->sync([['live', 'completed', 5, 2, 0]], email: 'sam@acme.test');
        $broken = $this->sync([['live', 'completed', 1, 0, 3]], email: 'pat@acme.test');

        Livewire::test(RecentSyncs::class)
            ->assertCanSeeTableRecords([$done, $broken])
            ->assertSee('sam@acme.test')->assertSee('Odoo → Shopify')
            ->assertSee('5 created · 2 existed')
            ->assertSee('1 created · 0 existed · 3 to fix');
    }

    public function test_each_kind_of_result_is_put_in_words(): void
    {
        $this->assertSame(['Not run yet', 'gray'], RecentSyncs::result($this->sync([])));
        $this->assertSame(['Dry run only', 'gray'], RecentSyncs::result($this->sync([['dry_run', 'completed', 9, 0, 0]])), 'a dry run creates nothing');
        $this->assertSame(['Asked for engineer help', 'warning'], RecentSyncs::result($this->sync([], ['status' => 'blocked'])));
        $this->assertSame(['Running', 'info'], RecentSyncs::result($this->sync([['live', 'running', 0, 0, 0]])));
        $this->assertSame(['4 created · 0 existed', 'success'], RecentSyncs::result($this->sync([['dry_run', 'completed', 4, 0, 0], ['live', 'completed', 4, 0, 0]])));
        $this->assertSame(['0 created · 0 existed · did not finish', 'danger'], RecentSyncs::result($this->sync([['live', 'failed', 0, 0, 0]])));
    }

    public function test_only_the_latest_eight_are_listed_and_a_sync_nobody_owns_is_left_out(): void
    {
        $old = $this->sync([], ['last_activity_at' => now()->subDays(3)]);
        $recent = [];
        foreach (range(1, 8) as $i) {
            $recent[] = $this->sync([], ['last_activity_at' => now()->subMinutes($i)]);
        }
        $anonymous = SyncSession::create(['current_step' => 2, 'last_activity_at' => now()]);

        Livewire::test(RecentSyncs::class)
            ->assertCanSeeTableRecords($recent)
            ->assertCanNotSeeTableRecords([$old, $anonymous]);
    }

    public function test_an_empty_system_says_so(): void
    {
        Livewire::test(RecentSyncs::class)->assertSee('No syncs yet');
        Livewire::test(LeadStats::class)->assertSee('0 in total');
    }
}
