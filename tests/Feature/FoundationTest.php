<?php

namespace Tests\Feature;

use App\Connectors\ConnectorException;
use App\Connectors\ConnectorManager;
use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Support\SafeUrl;
use App\Models\Platform;
use App\Models\SyncSession;
use App\Models\User;
use App\Services\WizardSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_safe_url_blocks_private_and_loopback_addresses_outside_local(): void
    {
        $this->app['env'] = 'production';

        foreach (['https://127.0.0.1', 'https://10.0.0.5', 'https://192.168.1.10', 'https://169.254.169.254', 'https://[::1]'] as $url) {
            try {
                SafeUrl::resolve($url);
                $this->fail("{$url} should have been rejected");
            } catch (ConnectorException $e) {
                $this->assertStringContainsString('private network', $e->getMessage());
            }
        }
    }

    public function test_safe_url_rejects_bad_schemes_and_embedded_credentials(): void
    {
        $this->app['env'] = 'production';

        foreach (['ftp://example.com', 'file:///etc/passwd', 'http://example.com', 'https://user:pass@example.com', 'not a url'] as $url) {
            try {
                SafeUrl::resolve($url);
                $this->fail("{$url} should have been rejected");
            } catch (ConnectorException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_capabilities_come_from_the_connectors_and_a_missing_connector_has_none(): void
    {
        $manager = app(ConnectorManager::class);

        $odoo = $manager->capabilities('odoo');
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $odoo['read']);
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $odoo['write']);
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $manager->capabilities('shopify')['read']);
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $manager->capabilities('cin7')['write']);
        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $manager->capabilities('brightpearl')['read']);
        $this->assertSame(['products', 'inventory'], $manager->capabilities('brightpearl')['write']);
        $this->assertNull($manager->capabilities('nonexistent'));
    }

    public function test_the_platforms_list_shows_what_each_connector_can_really_do(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $admin = User::create(['name' => 'A', 'email' => 'a@example.test']);
        $admin->role = User::ROLE_ADMIN;
        $admin->save();
        $this->actingAs($admin);

        $page = \Livewire\Livewire::test(\App\Filament\Resources\Platforms\Pages\ListPlatforms::class);
        $page->assertSee('Can read')->assertSee('Can write')->assertDontSee('no connector yet', 'every platform has a connector now');
    }

    public function test_admin_screens_render_and_settings_save(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $admin = User::create(['name' => 'A', 'email' => 'a@example.test']);
        $admin->role = User::ROLE_ADMIN;
        $admin->save();
        $lead = \App\Models\Lead::create(['name' => 'L', 'email' => 'l@example.test']);
        $session = SyncSession::create(['user_id' => $admin->id, 'current_step' => 3]);
        $session->forceFill(['source_credentials' => ['api_key' => 'super-secret']])->save();

        $this->actingAs($admin);
        foreach (['/admin/platforms', '/admin/leads', '/admin/sync-sessions', '/admin/wizard-settings-page',
            "/admin/leads/{$lead->id}/edit", '/admin/platforms/'.Platform::first()->id.'/edit'] as $url) {
            $this->get($url)->assertOk();
        }

        // Credentials must never reach the admin UI.
        $this->get("/admin/sync-sessions/{$session->uuid}")->assertOk()
            ->assertDontSee('super-secret')->assertSee('Stored (encrypted)');

        \Livewire\Livewire::test(\App\Filament\Pages\WizardSettingsPage::class)
            ->fillForm(['free_limits.records_per_run' => 75])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(75, app(WizardSettings::class)->get('free_limits.records_per_run'));

        // Warm must stay below hot.
        \Livewire\Livewire::test(\App\Filament\Pages\WizardSettingsPage::class)
            ->fillForm(['lead_rules.warm_threshold' => 90, 'lead_rules.hot_threshold' => 70])
            ->call('save')
            ->assertHasFormErrors(['lead_rules.warm_threshold']);
    }

    public function test_odoo_connection_test_never_throws_and_hides_internals(): void
    {
        $this->app['env'] = 'production';

        $result = (new OdooConnector([
            'url' => 'https://127.0.0.1', 'db' => 'x', 'username' => 'u', 'api_key' => 'secret-key',
        ]))->testConnection();

        $this->assertFalse($result->ok);
        $this->assertStringNotContainsString('secret-key', $result->message);
    }

    public function test_missing_credentials_give_a_friendly_failure(): void
    {
        $result = (new OdooConnector(['url' => 'https://example.com']))->testConnection();

        $this->assertFalse($result->ok);
        $this->assertSame('Please fill in every Odoo field.', $result->message);
    }

    public function test_only_implemented_platforms_are_available(): void
    {
        $manager = app(ConnectorManager::class);

        $this->assertTrue($manager->isImplemented('odoo'));
        $this->assertTrue($manager->isImplemented('shopify'));
        $this->assertTrue($manager->isImplemented('woocommerce'));
        $this->assertTrue($manager->isImplemented('brightpearl'));
        $this->assertFalse($manager->isImplemented('nonexistent'));
        $this->assertCount(4, $manager->credentialFields('odoo'));
    }

    public function test_session_credentials_are_encrypted_at_rest_and_purgeable(): void
    {
        $session = SyncSession::create(['current_step' => 4]);
        $session->forceFill(['source_credentials' => ['api_key' => 'super-secret']])->save();

        $raw = \DB::table('sync_sessions')->where('id', $session->id)->value('source_credentials');
        $this->assertStringNotContainsString('super-secret', $raw);
        $this->assertSame('super-secret', $session->fresh()->source_credentials['api_key']);
        $this->assertArrayNotHasKey('source_credentials', $session->toArray());

        $session->purgeCredentials();
        $this->assertNull($session->fresh()->source_credentials);
        $this->assertNotNull($session->fresh()->credentials_purged_at);
    }

    public function test_settings_fall_back_to_defaults_and_stored_values_override(): void
    {
        $settings = app(WizardSettings::class);
        $this->assertSame(50, $settings->get('free_limits.records_per_run'));

        $settings->save('free_limits', ['records_per_run' => 25]);
        $this->assertSame(25, $settings->get('free_limits.records_per_run'));
        $this->assertSame(100, $settings->get('free_limits.records_per_flow')); // untouched default
    }

    public function test_only_admins_can_open_the_admin_panel_and_role_is_not_mass_assignable(): void
    {
        $user = User::create(['name' => 'V', 'email' => 'v@example.test', 'role' => 'admin']);
        $this->assertSame('visitor', $user->fresh()->role);

        $this->get('/admin')->assertRedirect();                       // guests go to login
        $this->actingAs($user)->get('/admin')->assertForbidden();     // visitors are refused

        $admin = User::create(['name' => 'A', 'email' => 'a@example.test']);
        $admin->role = User::ROLE_ADMIN;
        $admin->save();
        $this->actingAs($admin)->get('/admin')->assertOk();
    }

    public function test_platform_seed_marks_unimplemented_connectors_coming_soon(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);

        $this->assertSame('active', Platform::where('slug', 'odoo')->value('status'));
        $this->assertSame('active', Platform::where('slug', 'shopify')->value('status'));
        $this->assertSame('active', Platform::where('slug', 'woocommerce')->value('status'));
        $this->assertSame('coming_soon', Platform::where('slug', 'brightpearl')->value('status'), 'built, but not tried on a real account yet');
        $this->assertSame('coming_soon', Platform::where('slug', 'cin7')->value('status'));
    }
}
