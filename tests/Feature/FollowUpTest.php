<?php

namespace Tests\Feature;

use App\Mail\FollowUpMail;
use App\Models\Lead;
use App\Services\LeadScorer;
use App\Services\WizardSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class FollowUpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function lead(string $temperature, int $hoursAgo, array $over = []): Lead
    {
        static $n = 0;
        $n++;

        $lead = Lead::create($over + [
            'name' => "Lead Number$n Smith", 'email' => "lead$n@acme.test", 'company' => 'Acme', 'status' => 'engaged',
            'temperature' => $temperature, 'score' => 50,
        ]);
        $lead->forceFill(['scored_at' => now()->subHours($hoursAgo)])->save();

        return $lead;
    }

    private function enable(array $routing = []): void
    {
        app(WizardSettings::class)->save('lead_rules', ['routing' => $routing + ['warm_followup_enabled' => true, 'cold_nurture_enabled' => true]]);
    }

    private function sendFollowUps(): void
    {
        $this->artisan('wizard:send-followups')->assertSuccessful();
    }

    // ── Scoring time ─────────────────────────────────────────────────────

    public function test_the_scoring_time_is_set_once_and_restarts_only_when_the_label_changes(): void
    {
        $lead = Lead::create(['name' => 'A B', 'email' => 'a@acme.test', 'status' => 'engaged', 'timeline' => 'now', 'sku_count' => 9000, 'monthly_orders' => 9000, 'job_title' => 'CEO', 'channels' => ['a', 'b']]);
        $scorer = app(LeadScorer::class);

        $scorer->scoreAndRoute($lead);
        $first = $lead->fresh()->scored_at;
        $this->assertNotNull($first);
        $this->assertSame('hot', $lead->fresh()->temperature);

        $this->travel(2)->hours();
        $scorer->scoreAndRoute($lead->fresh());
        $this->assertTrue($lead->fresh()->scored_at->equalTo($first), 'same label: the clock is not restarted');

        $lead->update(['sku_count' => 1, 'monthly_orders' => 1, 'timeline' => 'exploring', 'job_title' => 'Intern', 'channels' => ['a']]);
        $scorer->scoreAndRoute($lead->fresh());
        $this->assertSame('cold', $lead->fresh()->temperature);
        $this->assertTrue($lead->fresh()->scored_at->greaterThan($first), 'new label: timed from now');
    }

    // ── Who gets what, and when ──────────────────────────────────────────

    public function test_nothing_is_sent_until_an_admin_switches_follow_ups_on(): void
    {
        $this->lead('warm', 200);
        $this->lead('cold', 200);

        $this->sendFollowUps();

        Mail::assertNothingSent();
    }

    public function test_warm_leads_get_one_follow_up_after_a_day_and_cold_leads_one_nudge_after_three(): void
    {
        $this->enable();
        $warmDue = $this->lead('warm', 25);
        $warmEarly = $this->lead('warm', 2);
        $coldDue = $this->lead('cold', 80);
        $coldEarly = $this->lead('cold', 30);
        $hot = $this->lead('hot', 500);   // sales talks to hot leads, not an automatic email

        $this->sendFollowUps();

        Mail::assertSent(FollowUpMail::class, 2);
        Mail::assertSent(FollowUpMail::class, fn ($m) => $m->hasTo($warmDue->email) && $m->kind === 'warm');
        Mail::assertSent(FollowUpMail::class, fn ($m) => $m->hasTo($coldDue->email) && $m->kind === 'cold');
        Mail::assertNotSent(FollowUpMail::class, fn ($m) => $m->hasTo($warmEarly->email) || $m->hasTo($coldEarly->email) || $m->hasTo($hot->email));
        $this->assertNotNull($warmDue->fresh()->followup_sent_at);
        $this->assertNull($warmEarly->fresh()->followup_sent_at);

        // Only ever one email per lead: later, the early ones become due, but the first two get nothing more.
        $this->travel(10)->days();
        $this->sendFollowUps();
        $this->assertCount(1, Mail::sent(FollowUpMail::class, fn ($m) => $m->hasTo($warmDue->email)));
        $this->assertCount(1, Mail::sent(FollowUpMail::class, fn ($m) => $m->hasTo($coldDue->email)));
        $this->assertCount(1, Mail::sent(FollowUpMail::class, fn ($m) => $m->hasTo($warmEarly->email)), 'now it is due');
    }

    public function test_each_kind_can_be_switched_on_separately(): void
    {
        $this->enable(['warm_followup_enabled' => true, 'cold_nurture_enabled' => false]);
        $this->lead('warm', 30);
        $this->lead('cold', 100);

        $this->sendFollowUps();

        Mail::assertSent(FollowUpMail::class, 1);
        Mail::assertSent(FollowUpMail::class, fn ($m) => $m->kind === 'warm');
    }

    public function test_people_already_in_touch_or_unsubscribed_are_left_alone(): void
    {
        $this->enable();
        foreach (['converted', 'support_requested', 'quote_requested', 'call_requested', 'over_limit'] as $status) {
            $this->lead('warm', 100, ['status' => $status]);
        }
        $this->lead('warm', 100)->forceFill(['unsubscribed_at' => now()])->save();
        $noScore = Lead::create(['name' => 'No Score', 'email' => 'ns@acme.test', 'status' => 'engaged', 'temperature' => 'warm']);   // never timed

        $this->sendFollowUps();

        Mail::assertNothingSent();
        $this->assertNull($noScore->fresh()->followup_sent_at);
    }

    // ── The email ────────────────────────────────────────────────────────

    public function test_the_warm_email_offers_a_call_the_cold_one_links_back_and_both_can_be_unsubscribed_from(): void
    {
        config(['wizard.company_address' => '1 Example Street, Pune']);
        $this->enable(['booking_url' => 'https://cal.example.com/us']);
        $this->lead('warm', 30);
        $this->lead('cold', 100);

        $this->sendFollowUps();

        $sent = Mail::sent(FollowUpMail::class);
        $warm = $sent->first(fn ($m) => $m->kind === 'warm');
        $cold = $sent->first(fn ($m) => $m->kind === 'cold');

        $html = $warm->render();
        $this->assertStringContainsString('Book a short call', $html);
        $this->assertStringContainsString('https://cal.example.com/us', $html);
        $this->assertStringContainsString('Unsubscribe', $html);
        $this->assertStringContainsString('1 Example Street, Pune', $html);
        $this->assertStringContainsString('Hi Lead,', $html, 'addressed by first name');
        $this->assertStringContainsString($warm->unsubscribeUrl, str_replace('&amp;', '&', $html));
        $this->assertSame('<'.$warm->unsubscribeUrl.'>', $warm->headers()->text['List-Unsubscribe']);

        $this->assertStringContainsString('Try the free sync', $cold->render());
        $this->assertSame(route('wizard.landing'), $cold->actionUrl);
        $this->assertStringContainsString('Unsubscribe', $cold->render());
    }

    public function test_the_warm_email_has_no_button_without_a_valid_booking_link(): void
    {
        $this->enable(['booking_url' => 'javascript:alert(1)']);
        $this->lead('warm', 30);

        $this->sendFollowUps();

        Mail::assertSent(FollowUpMail::class, function (FollowUpMail $m) {
            $this->assertNull($m->actionUrl);
            $this->assertStringNotContainsString('javascript', $m->render());
            $this->assertStringContainsString('just reply to this email', strtolower($m->render()));

            return true;
        });
    }

    // ── Unsubscribe ──────────────────────────────────────────────────────

    public function test_the_unsubscribe_link_works_once_signed_and_stops_all_further_email(): void
    {
        $lead = $this->lead('warm', 30);

        $this->get(URL::signedRoute('wizard.unsubscribe', ['lead' => $lead->id]))->assertOk()->assertSee("You're unsubscribed", false);
        $this->assertNotNull($lead->fresh()->unsubscribed_at);

        $this->enable();
        $this->sendFollowUps();
        Mail::assertNothingSent();
    }

    public function test_an_unsigned_or_tampered_unsubscribe_link_does_nothing(): void
    {
        $mine = $this->lead('warm', 30);
        $theirs = $this->lead('warm', 30);

        $this->get(route('wizard.unsubscribe', ['lead' => $mine->id]))->assertForbidden();
        $tampered = str_replace('/'.$mine->id.'?', '/'.$theirs->id.'?', URL::signedRoute('wizard.unsubscribe', ['lead' => $mine->id]));
        $this->get($tampered)->assertForbidden();

        $this->assertNull($mine->fresh()->unsubscribed_at);
        $this->assertNull($theirs->fresh()->unsubscribed_at);
    }
}
