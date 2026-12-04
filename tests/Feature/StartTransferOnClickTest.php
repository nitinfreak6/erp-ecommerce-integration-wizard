<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncRun;
use App\Models\SyncSession;
use App\Models\User;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeConnector;
use Tests\TestCase;

/** On a live site the scheduled worker may only come round every 15 minutes, so the click itself starts the transfer. */
class StartTransferOnClickTest extends TestCase
{
    use RefreshDatabase;

    private SyncSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
        Mail::fake();
        FakeConnector::reset();
        FakeConnector::$data = ['products' => FakeConnector::products(3)];
        config([
            'connectors.platforms.odoo.connector' => FakeConnector::class,
            'connectors.platforms.shopify.connector' => FakeConnector::class,
            'queue.default' => 'database',   // as on the live site; the other tests run jobs on the spot
        ]);
        Platform::where('slug', 'shopify')->update(['status' => Platform::STATUS_ACTIVE]);

        $user = User::create(['name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'job_title' => 'COO']);
        $user->forceFill(['email_verified_at' => now(), 'web_session_token' => 'tok'])->save();
        $lead = Lead::create(['user_id' => $user->id, 'name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'job_title' => 'COO', 'status' => 'new']);

        $this->session = SyncSession::create([
            'user_id' => $user->id, 'lead_id' => $lead->id,
            'source_platform_id' => Platform::where('slug', 'odoo')->value('id'),
            'target_platform_id' => Platform::where('slug', 'shopify')->value('id'),
            'entities' => ['products'], 'current_step' => 5, 'last_activity_at' => now(),
        ]);
        $this->session->forceFill([
            'source_credentials' => ['host' => 'https://a.test', 'token' => 'good-token'],
            'target_credentials' => ['host' => 'https://b.test', 'token' => 'good-token'],
            'source_verified_at' => now(), 'target_verified_at' => now(),
        ])->save();
        $this->actingAs($user)->withSession(['wizard_token' => 'tok', 'wizard_sessions' => [$this->session->uuid]]);

        $this->post(route('wizard.select', $this->session), ['counts' => ['products' => 3], 'mapping' => []]);
        $this->post(route('wizard.dryrun', $this->session));
    }

    private function liveRun(): SyncRun
    {
        return $this->session->runs()->where('mode', SyncRun::MODE_LIVE)->sole();
    }

    public function test_the_transfer_runs_straight_after_the_click_without_a_worker(): void
    {
        $this->post(route('wizard.run', $this->session))
            ->assertRedirect(route('wizard.step', [$this->session, 6]))
            ->assertHeader('Content-Length', '0');

        $this->assertSame(SyncRun::STATUS_COMPLETED, $this->liveRun()->status);
        $this->assertSame(3, $this->liveRun()->created);
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing is left for the scheduled worker to run again');
    }

    public function test_it_can_be_switched_off_so_only_the_worker_runs_transfers(): void
    {
        config(['wizard.start_transfers_on_click' => false]);

        $this->post(route('wizard.run', $this->session));

        $this->assertSame(SyncRun::STATUS_QUEUED, $this->liveRun()->status);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_a_running_transfer_is_never_offered_to_a_second_worker_too_soon(): void
    {
        $this->assertGreaterThan((new \App\Jobs\RunSyncJob(1))->timeout, config('queue.connections.database.retry_after'));
    }
}
