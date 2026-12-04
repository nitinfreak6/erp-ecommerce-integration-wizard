<?php

namespace Tests\Feature;

use App\Connectors\Shopify\ShopifyConnector;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncSession;
use App\Models\User;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeConnector;
use Tests\TestCase;

class ConnectStepsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
        Mail::fake();
        FakeConnector::$seen = [];
        config([
            'connectors.platforms.odoo.connector' => FakeConnector::class,
            'connectors.platforms.shopify.connector' => FakeConnector::class,
        ]);
        Platform::where('slug', 'shopify')->update(['status' => Platform::STATUS_ACTIVE]);
    }

    /** A signed-in visitor who has finished step 3. */
    private function visitorAtStep4(bool $verified = true): SyncSession
    {
        $this->post('/sync', [
            'source_platform_id' => Platform::where('slug', 'odoo')->value('id'),
            'target_platform_id' => Platform::where('slug', 'shopify')->value('id'),
            'entities' => ['products', 'inventory'],
        ]);
        $session = SyncSession::firstOrFail();
        $this->post(route('wizard.contact', $session), [
            'name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'job_title' => 'COO',
            'sku_count' => 100, 'monthly_orders' => 50, 'channels' => ['b2b'], 'timeline' => 'now', 'action' => 'continue',
        ]);
        if ($verified) {
            User::where('email', 'sam@acme.test')->update(['email_verified_at' => now()]);
        }

        return $session->fresh();
    }

    private function good(): array
    {
        return ['host' => 'https://erp.acme.test', 'token' => 'good-token'];
    }

    public function test_an_unconfirmed_email_can_connect_straight_away(): void
    {
        $session = $this->visitorAtStep4(verified: false);

        $this->get(route('wizard.step', [$session, 3]))->assertOk()->assertDontSee('Verify your email');
        $this->post(route('wizard.connect', [$session, 3]), $this->good())
            ->assertRedirect(route('wizard.step', [$session, 4]));

        $this->assertNotNull($session->fresh()->source_credentials);
        $this->assertNull($session->user->fresh()->email_verified_at, 'connecting does not need the email to be confirmed');
    }

    public function test_step_four_shows_the_platforms_fields(): void
    {
        $session = $this->visitorAtStep4();

        $this->get(route('wizard.step', [$session, 3]))
            ->assertOk()
            ->assertSee('Connect Odoo')
            ->assertSee('Enter your Odoo details')
            ->assertSeeInOrder(['for="host"', '>Host</label>', 'for="token"', '>Token</label>', 'Connect and test'], false)   // all on one screen
            ->assertSee('https://shop.example')
            ->assertSee('Find it in settings.')
            ->assertSee('Let an engineer help me');
    }

    public function test_successful_connection_is_stored_encrypted_and_advances(): void
    {
        $session = $this->visitorAtStep4();

        $this->post(route('wizard.connect', [$session, 3]), $this->good())
            ->assertRedirect(route('wizard.step', [$session, 4]));

        $fresh = $session->fresh();
        $this->assertNotNull($fresh->source_verified_at);
        $this->assertSame(4, $fresh->current_step);
        $this->assertSame('good-token', $fresh->source_credentials['token']);
        $this->assertStringNotContainsString(
            'good-token',
            (string) DB::table('sync_sessions')->where('id', $session->id)->value('source_credentials'),
        );
        $this->assertSame(['role' => 'source', 'entities' => ['products', 'inventory']], FakeConnector::$seen[0]['context']);

        $this->post(route('wizard.connect', [$session, 4]), $this->good())
            ->assertRedirect(route('wizard.step', [$session, 5]));

        $fresh = $session->fresh();
        $this->assertNotNull($fresh->target_verified_at);
        $this->assertSame(5, $fresh->current_step);
        $this->assertSame('target', FakeConnector::$seen[1]['context']['role']);
        $this->get(route('wizard.step', [$session, 5]))->assertOk()->assertSee('How many products should we move?');
    }

    public function test_failed_connection_stores_nothing_and_never_echoes_the_secret(): void
    {
        $session = $this->visitorAtStep4();

        $response = $this->from(route('wizard.step', [$session, 3]))
            ->post(route('wizard.connect', [$session, 3]), ['host' => 'https://erp.acme.test', 'token' => 'wrong-secret']);
        $response->assertRedirect(route('wizard.step', [$session, 3]));

        $fresh = $session->fresh();
        $this->assertNull($fresh->source_credentials);
        $this->assertNull($fresh->source_verified_at);
        $this->assertSame(3, $fresh->current_step);

        $page = $this->get(route('wizard.step', [$session, 3]))->assertOk();
        $page->assertSee("We couldn't connect to Odoo.")->assertSee('The token was rejected.')
            ->assertSee('https://erp.acme.test')   // non-secret input is kept so they can fix a typo
            ->assertSee('Still stuck?')
            ->assertDontSee('wrong-secret');
    }

    public function test_every_field_is_required(): void
    {
        $session = $this->visitorAtStep4();

        $this->post(route('wizard.connect', [$session, 3]), ['host' => 'https://erp.acme.test'])
            ->assertSessionHasErrors('token');

        $this->assertSame([], FakeConnector::$seen);
    }

    public function test_steps_cannot_be_skipped_or_forged(): void
    {
        $session = $this->visitorAtStep4();

        // Target before source is connected.
        $this->post(route('wizard.connect', [$session, 4]), $this->good());
        $this->assertNull($session->fresh()->target_credentials);

        // Only steps 4 and 5 connect anything.
        $this->post(route('wizard.connect', [$session, 5]), $this->good())->assertNotFound();
        $this->assertSame([], FakeConnector::$seen);
    }

    public function test_another_visitor_cannot_connect_or_ask_for_help_on_someones_session(): void
    {
        $session = $this->visitorAtStep4();
        auth()->logout();
        $this->flushSession();

        $this->post(route('wizard.connect', [$session, 3]), $this->good())->assertNotFound();
        $this->post(route('wizard.help', $session))->assertNotFound();
        $this->assertNull($session->fresh()->source_credentials);
        $this->assertSame('in_progress', $session->fresh()->status);
    }

    public function test_connected_step_never_sends_the_saved_secret_back(): void
    {
        $session = $this->visitorAtStep4();
        $this->post(route('wizard.connect', [$session, 3]), $this->good());

        $this->get(route('wizard.step', [$session, 3]))
            ->assertOk()->assertSee('Odoo is connected')->assertDontSee('good-token')->assertDontSee('<input', false);

        $this->get(route('wizard.step', [$session, 3]).'?change=1')
            ->assertOk()->assertSee('Connect and test')->assertDontSee('good-token');
    }

    public function test_engineer_help_flags_the_lead_and_ends_the_self_serve_flow(): void
    {
        $session = $this->visitorAtStep4();

        $this->post(route('wizard.help', $session))->assertRedirect(route('wizard.step', [$session, 3]));

        $lead = Lead::firstOrFail();
        $this->assertTrue($lead->needs_support);
        $this->assertSame('support_requested', $lead->status);
        $this->assertSame('blocked', $session->fresh()->status);

        $this->get(route('wizard.step', [$session, 3]))->assertOk()->assertSee('An engineer will help you connect');
        // Credentials can no longer be submitted on a blocked session.
        $this->post(route('wizard.connect', [$session, 3]), $this->good());
        $this->assertNull($session->fresh()->source_credentials);
        // Visiting the wizard again starts fresh rather than resuming the blocked one.
        $this->get('/sync')->assertOk()->assertSee('Choose');
    }

    public function test_help_is_not_available_before_the_connection_steps(): void
    {
        $this->post('/sync', [
            'source_platform_id' => Platform::where('slug', 'odoo')->value('id'),
            'target_platform_id' => Platform::where('slug', 'shopify')->value('id'),
            'entities' => ['products'],
        ]);
        $session = SyncSession::firstOrFail();

        $this->post(route('wizard.help', $session));

        $this->assertSame('in_progress', $session->fresh()->status);
        $this->assertSame(0, Lead::count());
    }

    // ── Shopify connector ────────────────────────────────────────────────

    private function shopify(array $credentials, array $context = ['role' => 'source', 'entities' => ['products']]): ShopifyConnector
    {
        return new ShopifyConnector($credentials, $context);
    }

    private function fakeShopify(array $scopes, int $shopStatus = 200): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            '*/admin/api/*/shop.json' => Http::response(['shop' => ['name' => 'Acme Store']], $shopStatus),
            '*/admin/oauth/access_scopes.json' => Http::response(['access_scopes' => array_map(fn ($h) => ['handle' => $h], $scopes)]),
        ]);
    }

    public function test_shopify_connects_when_token_and_scopes_are_right(): void
    {
        $this->fakeShopify(['read_products']);

        $result = $this->shopify(['shop' => 'acme', 'access_token' => 'shpat_x'])->testConnection();

        $this->assertTrue($result->ok);
        $this->assertSame('Acme Store', $result->details['shop']);
        Http::assertSent(fn ($r) => $r->hasHeader('X-Shopify-Access-Token', 'shpat_x')
            && str_starts_with($r->url(), 'https://acme.myshopify.com/admin/api/'));
    }

    public function test_shopify_names_missing_permissions_and_write_implies_read(): void
    {
        $this->fakeShopify(['read_products']);
        $result = $this->shopify(['shop' => 'acme.myshopify.com', 'access_token' => 't'], ['role' => 'target', 'entities' => ['products', 'orders']])->testConnection();
        $this->assertFalse($result->ok);
        $this->assertStringContainsString('write_products', $result->message);
        $this->assertStringContainsString('write_orders', $result->message);

        $this->fakeShopify(['write_products']);
        $this->assertTrue($this->shopify(['shop' => 'acme', 'access_token' => 't'])->testConnection()->ok, 'write_products satisfies read_products');
    }

    public function test_shopify_explains_common_failures(): void
    {
        $this->fakeShopify([], 401);
        $this->assertStringContainsString('rejected the access token', $this->shopify(['shop' => 'acme', 'access_token' => 't'])->testConnection()->message);

        $this->fakeShopify([], 404);
        $this->assertStringContainsString('could not find that store', $this->shopify(['shop' => 'acme', 'access_token' => 't'])->testConnection()->message);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response('', 302)]);
        $this->assertStringContainsString('redirected', $this->shopify(['shop' => 'acme', 'access_token' => 't'])->testConnection()->message);
    }

    public function test_shopify_only_ever_calls_myshopify_dot_com(): void
    {
        Http::fake();

        foreach (['evil.test', 'acme.myshopify.com.evil.test', '169.254.169.254', 'localhost:8000', 'a b.myshopify.com', '.myshopify.com'] as $shop) {
            $result = $this->shopify(['shop' => $shop, 'access_token' => 't'])->testConnection();
            $this->assertFalse($result->ok, $shop);
        }

        Http::assertNothingSent();
    }

    public function test_shopify_exchanges_client_id_and_secret_for_a_token(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            '*/admin/oauth/access_token' => Http::response(['access_token' => 'exchanged-token', 'expires_in' => 86399]),
            '*/admin/api/*/shop.json' => Http::response(['shop' => ['name' => 'Acme Store']]),
            '*/admin/oauth/access_scopes.json' => Http::response(['access_scopes' => [['handle' => 'read_products']]]),
        ]);

        $result = $this->shopify(['shop' => 'acme', 'client_id' => 'cid', 'client_secret' => 'csecret'])->testConnection();

        $this->assertTrue($result->ok);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/admin/oauth/access_token')
            && $r['grant_type'] === 'client_credentials' && $r['client_id'] === 'cid' && $r['client_secret'] === 'csecret');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'shop.json') && $r->hasHeader('X-Shopify-Access-Token', 'exchanged-token'));
    }

    public function test_shopify_explains_a_rejected_client_secret_without_echoing_it(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*/admin/oauth/access_token' => Http::response(['error' => 'invalid_client'], 400)]);

        $result = $this->shopify(['shop' => 'acme', 'client_id' => 'cid', 'client_secret' => 'super-secret'])->testConnection();

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('did not accept the Client ID and secret', $result->message);
        $this->assertStringNotContainsString('super-secret', $result->message);
    }

    public function test_shopify_needs_some_form_of_credential(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake();

        $result = $this->shopify(['shop' => 'acme', 'client_id' => 'only-half'])->testConnection();

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('Enter your store address and your Admin API access token', $result->message);
        Http::assertNothingSent();
    }
}
