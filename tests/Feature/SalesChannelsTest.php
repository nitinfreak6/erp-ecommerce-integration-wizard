<?php

namespace Tests\Feature;

use App\Http\Controllers\WizardController;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncSession;
use App\Services\LeadScorer;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** "Where do you sell?" on the About you screen: every choice saves, shows again, and counts for the score. */
class SalesChannelsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
        Mail::fake();
    }

    private function newSession(): SyncSession
    {
        $this->post('/sync', [
            'source_platform_id' => Platform::where('slug', 'odoo')->value('id'),
            'target_platform_id' => Platform::where('slug', 'shopify')->value('id'),
            'entities' => ['products'],
        ]);

        return SyncSession::firstOrFail();
    }

    private function submit(SyncSession $session, array $channels, string $email = 'sam@acme.test')
    {
        return $this->post(route('wizard.contact', $session), [
            'name' => 'Sam Lee', 'email' => $email, 'company' => 'Acme', 'job_title' => 'COO',
            'sku_count' => 100, 'monthly_orders' => 50, 'channels' => $channels, 'timeline' => 'now', 'action' => 'continue',
        ]);
    }

    public function test_the_seven_choices_are_the_ones_on_the_screen(): void
    {
        $session = $this->newSession();
        $html = $this->get(route('wizard.step', [$session, 2]))->assertOk()->getContent();

        $this->assertSame(['shopify', 'woocommerce', 'amazon', 'ebay', 'b2b', 'retail', 'other'], array_keys(WizardController::CHANNELS));
        foreach (WizardController::CHANNELS as $key => $label) {
            $this->assertStringContainsString('name="channels[]" value="'.$key.'"', $html, $key);
            $this->assertStringContainsString($label, $html, $label);
        }
    }

    public function test_each_choice_on_its_own_is_saved_and_shown_ticked_again(): void
    {
        foreach (array_keys(WizardController::CHANNELS) as $i => $key) {
            auth()->logout();
            $this->flushSession();
            Lead::query()->delete();
            SyncSession::query()->delete();
            \App\Models\User::query()->delete();

            $session = $this->newSession();
            $this->submit($session, [$key], "visitor{$i}@acme.test")->assertRedirect(route('wizard.step', [$session, 3]));

            $lead = $session->fresh()->lead;
            $this->assertSame([$key], $lead->channels, "saving {$key}");

            // Back on the screen, exactly that one is ticked.
            $html = $this->get(route('wizard.step', [$session, 2]))->assertOk()->getContent();
            $this->assertSame(1, preg_match_all('/<input type="checkbox" name="channels\[\]" value="[a-z0-9]+" class="sr-only" checked/', $html), "ticked after saving {$key}");
            $this->assertStringContainsString('value="'.$key.'" class="sr-only" checked', $html, $key);
        }
    }

    public function test_all_seven_together_are_saved_and_count_as_many_channels(): void
    {
        $session = $this->newSession();
        $this->submit($session, array_keys(WizardController::CHANNELS))->assertRedirect();

        $lead = $session->fresh()->lead;
        $this->assertSame(array_keys(WizardController::CHANNELS), $lead->channels);

        $reasons = implode('|', app(LeadScorer::class)->evaluate($lead)['reasons']);
        $this->assertStringContainsString('Sells on 2+ channels', $reasons);
    }

    public function test_one_choice_is_not_multi_channel_but_two_are(): void
    {
        $scorer = app(LeadScorer::class);

        $one = implode('|', $scorer->evaluate(new Lead(['email' => 'a@acme.test', 'channels' => ['b2b']]))['reasons']);
        $two = implode('|', $scorer->evaluate(new Lead(['email' => 'a@acme.test', 'channels' => ['b2b', 'retail']]))['reasons']);

        $this->assertStringNotContainsString('Sells on 2+ channels', $one);
        $this->assertStringContainsString('Sells on 2+ channels', $two);
    }

    public function test_nothing_ticked_and_unknown_values_are_refused(): void
    {
        $session = $this->newSession();

        $this->submit($session, [])->assertSessionHasErrors('channels');
        $this->submit($session, ['carrier-pigeon'])->assertSessionHasErrors('channels.0');
        $this->submit($session, ['shopify', 'shopify', 'etsy'])->assertSessionHasErrors('channels.2');
        $this->assertNull($session->fresh()->lead);
    }
}
