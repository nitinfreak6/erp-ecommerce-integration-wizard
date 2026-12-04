<?php

namespace Tests\Feature;

use App\Mail\MagicLinkMail;
use App\Mail\ResumeSyncMail;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncSession;
use App\Models\User;
use App\Services\WizardLinks;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class WizardFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
        Mail::fake();
    }

    private function activate(string $slug): void
    {
        Platform::where('slug', $slug)->update(['status' => Platform::STATUS_ACTIVE]);
    }

    private function id(string $slug): int
    {
        return Platform::where('slug', $slug)->value('id');
    }

    private function startPayload(array $over = []): array
    {
        return array_merge([
            'source_platform_id' => $this->id('odoo'),
            'target_platform_id' => $this->id('shopify'),
            'entities' => ['products', 'inventory'],
        ], $over);
    }

    private function who(array $over = []): array
    {
        return array_merge(['name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'job_title' => 'COO'], $over);
    }

    private function business(array $over = []): array
    {
        return array_merge(['sku_count' => 100, 'monthly_orders' => 50, 'channels' => ['b2b'], 'timeline' => 'now'], $over);
    }

    /**
     * Starts a sync as a brand-new visitor and creates their account from the about-you screen with
     * "save and finish later", so they are signed in but still on that screen.
     */
    private function newVisitorWithAccount(string $email = 'sam@acme.test'): SyncSession
    {
        $this->activate('shopify');
        $this->post('/sync', $this->startPayload())->assertRedirect();
        $session = SyncSession::firstOrFail();
        $this->post(route('wizard.contact', $session), $this->who(['email' => $email, 'action' => 'save_later']))
            ->assertOk()->assertSee('Your progress is saved');

        return $session->fresh();
    }

    // ── Step 1 ───────────────────────────────────────────────────────────

    public function test_landing_and_step_one_render(): void
    {
        $this->get('/')->assertOk()->assertSee('Try a free sync');
        $this->get('/sync')->assertOk()->assertSee('Odoo')->assertSee('Shopify')->assertSee('Coming soon');
    }

    public function test_hidden_platforms_are_not_offered(): void
    {
        Platform::where('slug', 'cin7')->update(['status' => Platform::STATUS_HIDDEN]);

        $this->get('/sync')->assertOk()->assertDontSee('Cin7');
        $this->post('/sync', $this->startPayload(['target_platform_id' => $this->id('cin7')]))
            ->assertSessionHasErrors('target_platform_id');
    }

    public function test_inactive_platform_ends_in_waitlist_without_creating_a_session_or_account(): void
    {
        $this->post('/sync', $this->startPayload(['source_platform_id' => $this->id('brightpearl'), 'target_platform_id' => $this->id('shopify')]))
            ->assertOk()->assertSee('coming soon')->assertSee('Join the waitlist');

        $this->assertSame(0, SyncSession::count());

        $this->post('/sync/waitlist', [
            'name' => 'Wendy', 'email' => 'Wendy@Shop.test', 'platforms' => [$this->id('brightpearl')],
        ])->assertOk()->assertSee('waitlist');

        $lead = Lead::firstOrFail();
        $this->assertSame('wendy@shop.test', $lead->email);
        $this->assertSame('waitlist', $lead->status);
        $this->assertSame('Brightpearl', $lead->waitlist_platform);
        $this->assertSame(0, User::count());
    }

    public function test_waitlist_cannot_overwrite_an_existing_leads_details(): void
    {
        Lead::create(['name' => 'Real Name', 'email' => 'a@b.test', 'status' => 'engaged']);

        $this->post('/sync/waitlist', ['name' => 'Attacker', 'email' => 'a@b.test', 'platforms' => [$this->id('brightpearl')]]);

        $lead = Lead::where('email', 'a@b.test')->firstOrFail();
        $this->assertSame('Real Name', $lead->name);
        $this->assertSame('engaged', $lead->status);
    }

    public function test_step_one_validation(): void
    {
        $this->activate('shopify');

        // two ERPs
        $this->post('/sync', $this->startPayload(['target_platform_id' => $this->id('cin7')]))->assertSessionHasErrors('target_platform_id');
        // same platform twice
        $this->post('/sync', $this->startPayload(['target_platform_id' => $this->id('odoo')]))->assertSessionHasErrors('target_platform_id');
        // no data chosen
        $this->post('/sync', $this->startPayload(['entities' => []]))->assertSessionHasErrors('entities');
        // unknown data type
        $this->post('/sync', $this->startPayload(['entities' => ['customers']]))->assertSessionHasErrors('entities.0');

        $this->assertSame(0, SyncSession::count());
    }

    public function test_entities_must_be_offered_by_both_platforms(): void
    {
        $this->activate('shopify');
        Platform::where('slug', 'shopify')->update(['entities' => ['products']]);

        $this->post('/sync', $this->startPayload(['entities' => ['orders']]))->assertSessionHasErrors('entities');
        $this->post('/sync', $this->startPayload(['entities' => ['products']]))->assertRedirect();
    }

    public function test_both_directions_are_allowed(): void
    {
        $this->activate('shopify');

        $this->post('/sync', $this->startPayload([
            'source_platform_id' => $this->id('shopify'), 'target_platform_id' => $this->id('odoo'), 'entities' => ['products'],
        ]))->assertRedirect();

        $this->assertSame($this->id('shopify'), SyncSession::first()->source_platform_id);
    }

    public function test_data_types_a_direction_cannot_do_yet_are_refused_with_what_is_available(): void
    {
        $this->activate('shopify');
        $this->activate('brightpearl');

        // Brightpearl receives products and a first stock count, so a store cannot send it orders or shipments.
        $this->post('/sync', $this->startPayload([
            'source_platform_id' => $this->id('shopify'), 'target_platform_id' => $this->id('brightpearl'), 'entities' => ['products', 'orders'],
        ]))->assertSessionHasErrors(['entities' => 'Orders cannot be moved from Shopify to Brightpearl yet. Available now: Products and Inventory.']);

        $this->post('/sync', $this->startPayload(['source_platform_id' => $this->id('shopify'), 'target_platform_id' => $this->id('brightpearl'), 'entities' => ['fulfilment']]))
            ->assertSessionHasErrors(['entities' => 'Shipments cannot be moved from Shopify to Brightpearl yet. Available now: Products and Inventory.']);

        // Odoo now takes everything a store can send.
        $this->post('/sync', $this->startPayload(['source_platform_id' => $this->id('shopify'), 'target_platform_id' => $this->id('odoo'), 'entities' => ['inventory', 'fulfilment']]))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, SyncSession::count(), 'only the valid request made a session');
    }

    public function test_a_login_for_a_deleted_account_is_treated_as_a_new_visitor(): void
    {
        $this->activate('shopify');
        $ghost = User::create(['name' => 'Gone', 'email' => 'gone@acme.test']);
        $ghost->forceFill(['web_session_token' => 'tok'])->save();
        // What a browser holds: a login id in the session, for a user who has since been deleted.
        $this->withSession([auth()->guard('web')->getName() => $ghost->id, 'wizard_token' => 'tok']);
        $ghost->delete();

        // Used to crash with a foreign key error; now the stale login is dropped.
        $this->post('/sync', $this->startPayload())->assertRedirect();

        $session = SyncSession::firstOrFail();
        $this->assertNull($session->user_id);
        $this->assertGuest();
    }

    // ── Step 2: account and lead ─────────────────────────────────────────

    public function test_step_two_creates_a_passwordless_account_lead_and_signs_the_visitor_in(): void
    {
        $session = $this->newVisitorWithAccount();

        $user = User::where('email', 'sam@acme.test')->firstOrFail();
        $this->assertNull($user->password);
        $this->assertSame('visitor', $user->fresh()->role);
        $this->assertNull($user->email_verified_at);
        $this->assertAuthenticatedAs($user);

        $this->assertSame($user->id, $session->user_id);
        $this->assertSame(2, $session->current_step, 'saved for later: still on the about-you screen');
        $this->assertSame('Acme', $session->lead->company);
        $this->assertSame($user->id, $session->lead->user_id);
        $this->assertSame('new', $session->lead->status);
    }

    public function test_cannot_skip_ahead_of_the_current_step(): void
    {
        $this->activate('shopify');
        $this->post('/sync', $this->startPayload());
        $session = SyncSession::firstOrFail();

        $this->get(route('wizard.step', [$session, 3]))->assertRedirect(route('wizard.step', [$session, 2]));
        $this->get(route('wizard.step', [$session, 3]))->assertRedirect(route('wizard.step', [$session, 2]));
        $this->post(route('wizard.contact', $session), ['action' => 'continue'])->assertSessionHasErrors(['name', 'email', 'sku_count']);
    }

    public function test_existing_email_is_never_signed_in_from_a_form_post(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@acme.test']);
        $this->activate('shopify');
        $this->post('/sync', $this->startPayload());
        $session = SyncSession::firstOrFail();

        $this->post(route('wizard.contact', $session), $this->who([
            'name' => 'Someone Else', 'email' => 'OWNER@acme.test', 'company' => 'X', 'job_title' => 'Y', 'action' => 'continue',
        ]) + $this->business())->assertOk()->assertSee('already has an account');

        $this->assertGuest();
        $this->assertNull($session->fresh()->user_id);
        $this->assertSame('Owner', $owner->fresh()->name, 'posted details must not touch the real account');
        Mail::assertSent(MagicLinkMail::class, fn ($m) => $m->hasTo('owner@acme.test'));
    }

    public function test_magic_link_signs_in_attaches_the_session_and_verifies(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@acme.test']);
        $owner->forceFill(['web_session_token' => 'old-token'])->save();
        $this->activate('shopify');
        $this->post('/sync', $this->startPayload());
        $session = SyncSession::firstOrFail();

        $url = app(WizardLinks::class)->magicUrl($owner, $session);
        $this->get($url)->assertRedirect(route('wizard.show', $session));

        $this->assertAuthenticatedAs($owner);
        $this->assertNotNull($owner->fresh()->email_verified_at);
        $this->assertNotSame('old-token', $owner->fresh()->web_session_token);
        $this->assertSame($owner->id, $session->fresh()->user_id);
    }

    public function test_magic_links_must_be_signed_unexpired_and_never_work_for_admins(): void
    {
        $user = User::create(['name' => 'V', 'email' => 'v@acme.test']);
        $links = app(WizardLinks::class);

        $this->get("/auth/magic/{$user->id}")->assertForbidden();                          // unsigned
        $this->get($links->magicUrl($user).'&x=1')->assertForbidden();                      // tampered

        $this->travel(61)->minutes();
        $this->get($links->magicUrl($user))->assertRedirect();                              // fresh link made now works
        $expired = $links->magicUrl($user);
        $this->travel(61)->minutes();
        $this->get($expired)->assertForbidden();                                            // expired

        auth()->logout();
        $this->flushSession();
        $admin = User::create(['name' => 'A', 'email' => 'a@acme.test']);
        $admin->role = User::ROLE_ADMIN;
        $admin->save();
        $this->get($links->magicUrl($admin))->assertForbidden();
        $this->assertGuest();
    }

    public function test_someone_who_signs_up_with_another_persons_email_is_locked_out_once_the_owner_verifies(): void
    {
        $session = $this->newVisitorWithAccount('victim@acme.test');       // the "attacker" has an open session
        $user = User::where('email', 'victim@acme.test')->firstOrFail();
        $attackerToken = session('wizard_token');
        $this->assertNotNull($attackerToken);

        // The real owner opens the link from their inbox.
        $this->flushSession();
        auth()->logout();
        $this->get(app(WizardLinks::class)->magicUrl($user, $session))->assertRedirect();
        $this->assertNotSame($attackerToken, $user->fresh()->web_session_token);

        // The attacker's browser still holds the old token and is refused.
        auth()->logout();
        $this->flushSession();
        $this->actingAs($user->fresh())->withSession(['wizard_token' => $attackerToken, 'wizard_sessions' => [$session->uuid]])
            ->get(route('wizard.step', [$session, 3]))
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_sessions_are_private_to_their_owner(): void
    {
        $session = $this->newVisitorWithAccount();

        // a different logged-in visitor
        auth()->logout();
        $this->flushSession();
        $other = User::create(['name' => 'O', 'email' => 'o@x.test']);
        $other->forceFill(['web_session_token' => 't'])->save();
        $this->withSession(['wizard_token' => 't'])->actingAs($other)
            ->get(route('wizard.step', [$session, 3]))->assertNotFound();

        // an anonymous visitor with only the URL
        auth()->logout();
        $this->flushSession();
        $this->get(route('wizard.show', $session))->assertNotFound();
    }

    // ── Step 3 and later ─────────────────────────────────────────────────

    public function test_continuing_saves_business_details_and_opens_connecting_without_an_email_check(): void
    {
        $session = $this->newVisitorWithAccount();

        $this->post(route('wizard.contact', $session), $this->who() + $this->business([
            'action' => 'continue', 'sku_count' => 1200, 'monthly_orders' => 800, 'channels' => ['shopify', 'amazon'],
        ]))->assertRedirect(route('wizard.step', [$session, 3]));

        $lead = $session->lead->fresh();
        $this->assertSame(1200, $lead->sku_count);
        $this->assertSame(800, $lead->monthly_orders);
        $this->assertSame(['shopify', 'amazon'], $lead->channels);
        $this->assertSame('now', $lead->timeline);

        // No confirmation email is sent and none is needed: the next step opens at once.
        Mail::assertNotSent(MagicLinkMail::class);
        $this->get(route('wizard.step', [$session, 3]))->assertOk()->assertSee('Connect Odoo')->assertDontSee('Verify your email');
    }

    public function test_the_about_you_screen_validates_everything_before_moving_on(): void
    {
        $session = $this->newVisitorWithAccount();

        $this->post(route('wizard.contact', $session), ['action' => 'continue'])
            ->assertSessionHasErrors(['name', 'company', 'job_title', 'sku_count', 'monthly_orders', 'channels', 'timeline']);
        $this->post(route('wizard.contact', $session), $this->who() + [
            'action' => 'continue', 'sku_count' => -5, 'monthly_orders' => 'many', 'channels' => ['carrier-pigeon'], 'timeline' => 'yesterday',
        ])->assertSessionHasErrors(['sku_count', 'monthly_orders', 'channels.0', 'timeline']);

        $this->assertSame(2, $session->fresh()->current_step);
    }

    public function test_save_and_finish_later_accepts_partial_data_and_emails_a_resume_link(): void
    {
        $session = $this->newVisitorWithAccount();

        $this->post(route('wizard.contact', $session), $this->who(['action' => 'save_later', 'sku_count' => 40]))
            ->assertOk()->assertSee('Your progress is saved');

        $this->assertSame(40, $session->lead->fresh()->sku_count);
        $this->assertNotNull($session->fresh()->saved_at);
        $this->assertSame(2, $session->fresh()->current_step);
        Mail::assertSent(ResumeSyncMail::class, fn ($m) => $m->hasTo('sam@acme.test') && $m->kind === 'saved');
    }

    public function test_resume_link_signs_the_visitor_back_in_and_is_signed_and_expiring(): void
    {
        $session = $this->newVisitorWithAccount();
        $url = app(WizardLinks::class)->resumeUrl($session);

        auth()->logout();
        $this->flushSession();
        $this->get(route('wizard.resume', $session))->assertForbidden();   // unsigned
        $this->get($url)->assertRedirect(route('wizard.show', $session));
        $this->assertAuthenticatedAs($session->user);
        $this->get(route('wizard.step', [$session, 2]))->assertOk();

        auth()->logout();
        $this->flushSession();
        $this->travel(8)->days();
        $this->get($url)->assertForbidden();                                // expired after 7 days
    }

    public function test_reminders_go_out_once_at_one_hour_and_once_at_24_hours(): void
    {
        $session = $this->newVisitorWithAccount();
        $this->post(route('wizard.contact', $session), $this->who(['action' => 'save_later']));
        Mail::fake(); // forget the "saved" email

        $this->artisan('wizard:send-reminders');
        Mail::assertNothingSent();                                          // too early

        $this->travel(61)->minutes();
        $this->artisan('wizard:send-reminders');
        $this->artisan('wizard:send-reminders');                            // second run must not repeat it
        Mail::assertSent(ResumeSyncMail::class, 1);
        Mail::assertSent(ResumeSyncMail::class, fn ($m) => $m->kind === 'reminder_1h');

        $this->travel(24)->hours();
        $this->artisan('wizard:send-reminders');
        $this->artisan('wizard:send-reminders');
        Mail::assertSent(ResumeSyncMail::class, 2);
        Mail::assertSent(ResumeSyncMail::class, fn ($m) => $m->kind === 'reminder_24h');
    }

    public function test_no_reminders_once_the_visitor_continues(): void
    {
        $session = $this->newVisitorWithAccount();
        $this->post(route('wizard.contact', $session), $this->who(['action' => 'save_later']));
        $this->post(route('wizard.contact', $session), $this->who() + $this->business([
            'action' => 'continue', 'sku_count' => 1, 'monthly_orders' => 1, 'channels' => ['other'], 'timeline' => 'later',
        ]));
        Mail::fake();

        $this->travel(2)->days();
        $this->artisan('wizard:send-reminders');

        Mail::assertNothingSent();
    }

    // ── Sign-in by email ─────────────────────────────────────────────────

    public function test_login_form_gives_the_same_answer_whether_or_not_an_account_exists(): void
    {
        User::create(['name' => 'V', 'email' => 'v@acme.test']);
        $admin = User::create(['name' => 'A', 'email' => 'a@acme.test']);
        $admin->role = User::ROLE_ADMIN;
        $admin->save();

        $known = $this->post('/login', ['email' => 'v@acme.test'])->assertOk()->getContent();
        Mail::assertSent(MagicLinkMail::class, 1);

        $this->post('/login', ['email' => 'nobody@acme.test'])->assertOk()->assertSee('If there is an account');
        $this->post('/login', ['email' => 'a@acme.test'])->assertOk()->assertSee('If there is an account');
        Mail::assertSent(MagicLinkMail::class, 1);                           // none for unknown or admin
        $this->assertStringContainsString('If there is an account', $known);
    }

    public function test_the_wizard_remembers_an_in_progress_session_in_the_same_browser(): void
    {
        $session = $this->newVisitorWithAccount();

        $this->get('/sync')->assertRedirect(route('wizard.show', $session));
        $this->get('/sync?new=1')->assertOk()->assertSee('Where does your data live today?');
    }

    public function test_tokens_are_unguessable(): void
    {
        $session = $this->newVisitorWithAccount();

        $this->assertTrue(Str::isUuid($session->uuid));
        $this->assertArrayNotHasKey('web_session_token', $session->user->toArray());
    }
}
