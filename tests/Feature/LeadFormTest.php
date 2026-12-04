<?php

namespace Tests\Feature;

use App\Filament\Resources\Leads\Pages\EditLead;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** The lead's page shows the visitor's answers in the wizard's words, and saving never changes them. */
class LeadFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.test']);
        $admin->role = User::ROLE_ADMIN;
        $admin->save();
        $this->actingAs($admin);
    }

    public function test_the_answers_read_like_the_wizard(): void
    {
        $lead = Lead::create(['name' => 'Sam', 'email' => 'sam@acme.test', 'status' => 'new',
            'sku_count' => 1200, 'monthly_orders' => 80, 'channels' => ['b2b', 'retail'], 'timeline' => 'quarter']);

        Livewire::test(EditLead::class, ['record' => $lead->id])
            ->assertSee('Products they sell (about)')->assertSee('Orders a month (about)')
            ->assertSee('Where they sell')->assertSee('Wants it running')
            ->assertSet('data.channels', ['B2B portal', 'Retail / POS'])
            ->assertSet('data.timeline', 'This quarter')
            ->assertDontSee('SKUs');
    }

    public function test_saving_the_page_keeps_the_stored_answers_as_they_were(): void
    {
        $lead = Lead::create(['name' => 'Sam', 'email' => 'sam@acme.test', 'status' => 'new',
            'sku_count' => 1200, 'monthly_orders' => 80, 'channels' => ['b2b', 'retail'], 'timeline' => 'quarter']);

        Livewire::test(EditLead::class, ['record' => $lead->id])
            ->fillForm(['status' => 'engaged'])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $lead->fresh();
        $this->assertSame('engaged', $fresh->status);
        $this->assertSame(['b2b', 'retail'], $fresh->channels);
        $this->assertSame('quarter', $fresh->timeline);
        $this->assertSame([1200, 80], [$fresh->sku_count, $fresh->monthly_orders]);
    }

    public function test_a_lead_who_has_not_answered_opens_cleanly(): void
    {
        $lead = Lead::create(['name' => 'Wendy', 'email' => 'w@shop.test', 'status' => 'waitlist']);

        Livewire::test(EditLead::class, ['record' => $lead->id])
            ->assertOk()
            ->assertSet('data.channels', [])
            ->assertSet('data.timeline', null);
    }
}
