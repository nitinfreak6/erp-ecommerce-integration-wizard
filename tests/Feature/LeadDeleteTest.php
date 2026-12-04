<?php

namespace Tests\Feature;

use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncRun;
use App\Models\SyncSession;
use App\Models\User;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** An admin can delete a lead, and with it the person's account, syncs and results. */
class LeadDeleteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    private function admin(): User
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.test']);
        $admin->role = User::ROLE_ADMIN;
        $admin->save();

        return $admin;
    }

    /** @return array{user:User,lead:Lead,session:SyncSession} */
    private function visitor(string $email = 'v@acme.test'): array
    {
        $user = User::create(['name' => 'V', 'email' => $email]);
        $lead = Lead::create(['user_id' => $user->id, 'name' => 'V', 'email' => $email, 'status' => 'new']);
        $session = SyncSession::create([
            'user_id' => $user->id, 'lead_id' => $lead->id,
            'source_platform_id' => Platform::where('slug', 'odoo')->value('id'), 'target_platform_id' => Platform::where('slug', 'shopify')->value('id'),
            'entities' => ['products'], 'current_step' => 7, 'source_credentials' => ['token' => 'secret'],
        ]);
        $run = SyncRun::create(['sync_session_id' => $session->id, 'entity' => 'products', 'mode' => 'live', 'status' => 'completed', 'total' => 1, 'created' => 1, 'skipped' => 0, 'failed' => 0]);
        $run->records()->create(['source_ref' => '1', 'match_key' => 'SKU', 'status' => 'created', 'payload' => ['name' => 'Mug']]);

        return compact('user', 'lead', 'session');
    }

    public function test_erasing_a_lead_removes_the_account_the_syncs_and_the_results(): void
    {
        ['user' => $user, 'lead' => $lead, 'session' => $session] = $this->visitor();
        $other = $this->visitor('other@acme.test');

        $lead->erase();

        $this->assertNull(Lead::find($lead->id));
        $this->assertNull(User::find($user->id));
        $this->assertNull(SyncSession::find($session->id));
        $this->assertSame(0, SyncRun::where('sync_session_id', $session->id)->count());
        $this->assertSame(0, \App\Models\SyncRunRecord::whereHas('run', fn ($q) => $q->where('sync_session_id', $session->id))->count());

        // Somebody else's data is untouched.
        $this->assertNotNull(Lead::find($other['lead']->id));
        $this->assertNotNull(User::find($other['user']->id));
        $this->assertSame(1, SyncRun::where('sync_session_id', $other['session']->id)->count());
    }

    public function test_a_waitlist_lead_without_an_account_can_be_erased(): void
    {
        $lead = Lead::create(['name' => 'Wendy', 'email' => 'w@shop.test', 'status' => 'waitlist']);

        $lead->erase();

        $this->assertNull(Lead::find($lead->id));
    }

    public function test_an_admin_account_is_never_deleted_with_its_lead(): void
    {
        $admin = $this->admin();
        $lead = Lead::create(['user_id' => $admin->id, 'name' => 'Admin', 'email' => $admin->email, 'status' => 'new']);

        $lead->erase();

        $this->assertNull(Lead::find($lead->id));
        $this->assertNotNull(User::find($admin->id), 'the admin can still sign in');
    }

    public function test_the_admin_list_has_a_delete_action(): void
    {
        $this->actingAs($this->admin());
        ['lead' => $lead, 'user' => $user] = $this->visitor();

        Livewire::test(ListLeads::class)
            ->assertTableActionExists('erase')
            ->callTableAction('erase', $lead)
            ->assertHasNoTableActionErrors();

        $this->assertNull(Lead::find($lead->id));
        $this->assertNull(User::find($user->id));
    }

    public function test_the_admin_can_delete_several_leads_at_once(): void
    {
        $this->actingAs($this->admin());
        $a = $this->visitor('a@acme.test');
        $b = $this->visitor('b@acme.test');
        $keep = $this->visitor('keep@acme.test');

        Livewire::test(ListLeads::class)
            ->callTableBulkAction('erase', [$a['lead']->id, $b['lead']->id]);

        $this->assertNull(Lead::find($a['lead']->id));
        $this->assertNull(Lead::find($b['lead']->id));
        $this->assertNotNull(Lead::find($keep['lead']->id));
    }

    public function test_the_edit_page_can_delete_the_lead_and_only_admins_reach_it(): void
    {
        ['lead' => $lead] = $this->visitor();

        // A visitor is refused.
        $this->actingAs(User::where('email', 'v@acme.test')->first())->get('/admin/leads')->assertForbidden();

        $this->actingAs($this->admin());
        Livewire::test(EditLead::class, ['record' => $lead->id])
            ->callAction('erase')
            ->assertRedirect();

        $this->assertNull(Lead::find($lead->id));
    }
}
