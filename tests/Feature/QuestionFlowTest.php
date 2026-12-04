<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncSession;
use App\Models\User;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The choose screens ask one question at a time, about you and each system's connection are one screen each, and all of it still works without JavaScript. */
class QuestionFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
        Mail::fake();
    }

    private function id(string $slug): int
    {
        return Platform::where('slug', $slug)->value('id');
    }

    private function visitor(string $targetSlug = 'shopify', int $step = 2): SyncSession
    {
        $user = User::create(['name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'job_title' => 'COO']);
        $user->forceFill(['email_verified_at' => now(), 'web_session_token' => 'tok'])->save();
        $lead = Lead::create(['user_id' => $user->id, 'name' => 'Sam Lee', 'email' => 'sam@acme.test', 'status' => 'new']);
        $session = SyncSession::create([
            'user_id' => $user->id, 'lead_id' => $lead->id,
            'source_platform_id' => $this->id('odoo'), 'target_platform_id' => $this->id($targetSlug),
            'entities' => ['products'], 'current_step' => $step, 'last_activity_at' => now(),
        ]);
        $this->actingAs($user)->withSession(['wizard_token' => 'tok', 'wizard_sessions' => [$session->uuid]]);

        return $session;
    }

    private function slides(string $html): int
    {
        return substr_count($html, '<section data-slide');
    }

    public function test_the_choose_screens_are_three_questions_and_know_what_each_pair_can_move(): void
    {
        $page = $this->get('/sync?new=1')->assertOk()
            ->assertSee('Where does your data live today?')
            ->assertSee('And where should it go?')
            ->assertSee('What would you like to move?');

        $this->assertSame(3, $this->slides($page->getContent()), 'one question per screen');

        // The page carries a map of what each pair supports, so unavailable choices can be greyed out.
        preg_match('/const capabilities = (\{.*?\});\n/s', $page->getContent(), $m);
        $caps = json_decode($m[1], true);
        $odoo = $this->id('odoo');
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $caps[$odoo][$this->id('shopify')]);
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $caps[$this->id('shopify')][$odoo], 'Odoo now receives stock and shipments too');
        $this->assertArrayNotHasKey($this->id('brightpearl'), $caps[$odoo] ?? [], 'an ERP pairs with a store, not another ERP');
    }

    public function test_the_journey_shows_numbered_steps_and_the_landing_page_does_not(): void
    {
        $session = $this->visitor();

        foreach (['/', '/login'] as $url) {
            $this->get($url)->assertOk()->assertDontSee('aria-label="Your steps"', false);
        }

        // Seven numbered steps: about you and your business are one of them.
        $html = $this->get('/sync?new=1')->assertOk()->assertSee('aria-label="Your steps"', false)->getContent();
        $this->assertSame(7, substr_count($html, 'class="relative flex flex-1 flex-col'));
        $this->assertSame(1, substr_count($html, 'aria-current="step"'));

        $html = $this->get(route('wizard.step', [$session, 2]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<li[^>]*aria-current="step"[^>]*>.*?About you/s', $html);
        $this->assertStringNotContainsString('of 8', strip_tags($html));
    }

    public function test_about_you_and_your_business_are_on_one_screen(): void
    {
        // Anonymous: name, email, company, role, then the business questions, all on one page.
        $this->post('/sync', ['source_platform_id' => $this->id('odoo'), 'target_platform_id' => $this->id('shopify'), 'entities' => ['products']]);
        $session = SyncSession::firstOrFail();
        $html = $this->get(route('wizard.step', [$session, 2]))->assertOk()
            ->assertSee('Your name')->assertSee('Work email')->assertSee('Company')->assertSee('Your role')
            ->assertSee('Roughly how many products do you sell?')
            ->assertSee('How many orders do you get each month?')
            ->assertSee('Where do you sell?')
            ->assertSee('When would you like this running?')
            ->assertSee('Under 100')->assertSee('5,000+')
            ->assertSee('Save and finish later')->getContent();
        $this->assertSame(0, $this->slides($html), 'a single screen, not one question at a time');
        $this->assertStringContainsString('data-plain-form', $html);

        // Signed in: the email question is left out.
        $known = $this->visitor(step: 2);
        $this->get(route('wizard.step', [$known, 2]))->assertOk()->assertDontSee('Work email')->assertSee('Your name');
    }

    public function test_shopify_asks_only_for_the_store_address_and_access_token(): void
    {
        $session = $this->visitor('shopify', step: 4);
        $session->forceFill(['source_verified_at' => now()])->save();
        $session->user->forceFill(['email_verified_at' => now()])->save();

        // The old "other way" address shows the same screen.
        foreach (['', '?alt=1'] as $query) {
            $html = $this->get(route('wizard.step', [$session, 4]).$query)->assertOk()
                ->assertSeeInOrder(['Store address', 'Admin API access token', 'Connect and test'])
                ->assertDontSee('Client ID')
                ->assertDontSee('Client secret')
                ->assertDontSee('instead')->getContent();
            $this->assertSame(['shop', 'access_token'], $this->requiredFields($html));
            $this->assertSame(0, $this->slides($html), 'one screen, not one question at a time');
            $this->assertStringContainsString('data-plain-form', $html);
        }

        // Sending just those two connects the store.
        \Illuminate\Support\Facades\Http::fake([
            '*/admin/api/*/shop.json' => \Illuminate\Support\Facades\Http::response(['shop' => ['name' => 'Acme Store']]),
            '*/admin/oauth/access_scopes.json' => \Illuminate\Support\Facades\Http::response(['access_scopes' => [['handle' => 'write_products']]]),
        ]);

        $this->post(route('wizard.connect', [$session, 4]), ['shop' => 'acme', 'access_token' => 'shpat_x'])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('connect_error');

        $this->assertNotNull($session->fresh()->target_verified_at);
        $this->assertSame(['shop' => 'acme', 'access_token' => 'shpat_x'], $session->fresh()->target_credentials);
        \Illuminate\Support\Facades\Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/admin/oauth/access_token'));
    }

    /** @return list<string> the connection fields on the page that must be filled in */
    private function requiredFields(string $html): array
    {
        preg_match_all('/<input class="sw-input[^>]*?name="([a-z_]+)"[^>]*?\srequired\s/s', $html, $m);

        return $m[1];
    }

    public function test_every_system_is_connected_on_one_screen_with_a_numbered_box_per_detail(): void
    {
        $session = $this->visitor('shopify', step: 3);

        $html = $this->get(route('wizard.step', [$session, 3]))->assertOk()
            ->assertSeeInOrder(['Enter your Odoo details', 'Odoo URL', 'Database name', 'Username (email)', 'API key', 'Connect and test'])
            ->getContent();

        $this->assertSame(['url', 'db', 'username', 'api_key'], $this->requiredFields($html));
        $this->assertSame(4, substr_count($html, 'data-error-for='), 'each box has its own place for a message');
        $this->assertSame(1, substr_count($html, 'encrypted, and removed when you finish'), 'said once, not per box');
        $this->assertMatchesRegularExpression('/<button type="submit" class="sw-btn sw-btn-primary/', $html, 'a real button: it works without JavaScript');
    }

    public function test_the_page_still_works_without_javascript(): void
    {
        $html = $this->get('/sync?new=1')->assertOk()->getContent();

        // Real fields and a real submit button are in the page; JavaScript only reveals one question at a time.
        $this->assertStringContainsString('name="source_platform_id"', $html);
        $this->assertStringContainsString('name="entities[]"', $html);
        $this->assertMatchesRegularExpression('/<button type="submit" data-submit/', $html);
        $this->assertStringContainsString('<form method="POST"', $html);
    }

    public function test_the_progress_bar_is_present_during_the_journey_but_not_on_the_landing_page(): void
    {
        $this->get('/')->assertOk()->assertDontSee('data-progress', false);
        $this->get('/sync?new=1')->assertOk()->assertSee('data-progress', false)->assertSee('role="progressbar"', false);
    }
}
