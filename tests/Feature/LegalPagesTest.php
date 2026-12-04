<?php

namespace Tests\Feature;

use App\Models\Platform;
use App\Models\SyncSession;
use App\Services\WizardSettings;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class LegalPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
        Mail::fake();
    }

    public function test_privacy_and_terms_are_open_to_everyone(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('Privacy notice')->assertSee('What we keep from your systems')
            ->assertSee('24 hours', false);
        $this->get('/terms')->assertOk()->assertSee('Terms of use')->assertSee('creates new records')->assertSee('Also update products that already exist')->assertSee('It does not delete anything.');
    }

    public function test_the_pages_use_the_free_limits_and_the_sales_email_from_the_admin(): void
    {
        $this->get('/terms')->assertSee('imminentsoftwares.com', false)->assertSee('50 records');

        app(WizardSettings::class)->save('lead_rules', ['routing' => ['sales_email' => 'hello@example.test']]);

        $this->get('/privacy')->assertSee('hello@example.test');
    }

    public function test_every_page_links_to_them_and_the_about_you_screen_asks_for_agreement(): void
    {
        $this->get('/')->assertOk()->assertSee(route('legal.privacy'), false)->assertSee(route('legal.terms'), false);

        $this->post('/sync', [
            'source_platform_id' => Platform::where('slug', 'odoo')->value('id'),
            'target_platform_id' => Platform::where('slug', 'shopify')->value('id'),
            'entities' => ['products'],
        ]);
        $session = SyncSession::firstOrFail();

        $this->get(route('wizard.step', [$session, 2]))->assertOk()
            ->assertSee('By continuing you agree to the')
            ->assertSee('Every email can be unsubscribed from');
    }
}
