<?php

namespace Tests\Feature;

use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncRun;
use App\Models\SyncSession;
use App\Models\User;
use App\Services\LeadExport;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** The admin can take the leads away as a spreadsheet. */
class LeadExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    private function lead(array $over = []): Lead
    {
        return Lead::create($over + ['name' => 'Sam Lee', 'email' => 'sam@acme.test', 'status' => 'new']);
    }

    private function admin(): User
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.test']);
        $admin->role = User::ROLE_ADMIN;
        $admin->save();

        return $admin;
    }

    /** @return list<array<string,string>> the rows, keyed by heading */
    private function rows(string $csv): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'Excel needs the byte-order mark');
        $lines = array_map(fn ($l) => str_getcsv($l, ',', '"', '\\'), array_filter(explode("\n", substr($csv, 3))));
        $head = array_shift($lines);

        return array_map(fn ($l) => array_combine($head, $l), array_values($lines));
    }

    public function test_each_lead_is_a_row_with_readable_values_and_its_sync(): void
    {
        $lead = $this->lead([
            'company' => 'Ácme Ünd Co', 'job_title' => 'COO', 'sku_count' => 1200, 'monthly_orders' => 80,
            'channels' => ['b2b', 'retail'], 'timeline' => 'quarter', 'score' => 45, 'temperature' => 'warm',
            'status' => 'quote_requested', 'needs_support' => true, 'campaign' => 'expo26',
        ]);
        $session = SyncSession::create([
            'lead_id' => $lead->id, 'source_platform_id' => Platform::where('slug', 'odoo')->value('id'),
            'target_platform_id' => Platform::where('slug', 'shopify')->value('id'), 'entities' => ['products'], 'current_step' => 7,
        ]);
        foreach ([['live', 5], ['dry_run', 99]] as [$mode, $created]) {
            SyncRun::create(['sync_session_id' => $session->id, 'entity' => 'products', 'mode' => $mode, 'status' => 'completed', 'total' => $created, 'created' => $created, 'skipped' => 0, 'failed' => 0]);
        }

        $row = $this->rows(app(LeadExport::class)->csv(Lead::all()))[0];

        $this->assertSame('Ácme Ünd Co', $row['Company']);
        $this->assertSame('1200', $row['Products (about)']);
        $this->assertSame('B2B portal, Retail / POS', $row['Sells on']);
        $this->assertSame('This quarter', $row['Wants it running']);
        $this->assertSame('Quote requested', $row['Status']);
        $this->assertSame('Yes', $row['Asked for help']);
        $this->assertSame('Odoo to Shopify', $row['Latest sync']);
        $this->assertSame('5', $row['Records created'], 'a dry run creates nothing, so it is not counted');
    }

    public function test_a_waitlist_lead_with_little_to_say_exports_cleanly(): void
    {
        $this->lead(['status' => 'waitlist', 'waitlist_platform' => 'Brightpearl']);

        $row = $this->rows(app(LeadExport::class)->csv(Lead::all()))[0];

        $this->assertSame('Brightpearl', $row['Waitlist for']);
        $this->assertSame('', $row['Sells on']);
        $this->assertSame('', $row['Latest sync']);
        $this->assertSame('0', $row['Records created']);
    }

    public function test_text_that_looks_like_a_formula_is_neutralised(): void
    {
        $this->lead(['name' => '=HYPERLINK("http://evil.test","x")', 'company' => '+1+1', 'job_title' => '@SUM(A1)', 'campaign' => '-2']);

        $row = $this->rows(app(LeadExport::class)->csv(Lead::all()))[0];

        foreach (['Name', 'Company', 'Role', 'Campaign'] as $column) {
            $this->assertStringStartsWith("'", $row[$column], $column);
        }
    }

    public function test_the_export_button_downloads_what_the_filter_shows(): void
    {
        $this->actingAs($this->admin());
        $this->lead(['name' => 'Hot One', 'email' => 'hot@acme.test', 'temperature' => 'hot']);
        $this->lead(['name' => 'Cold One', 'email' => 'cold@acme.test', 'temperature' => 'cold']);

        $page = Livewire::test(ListLeads::class)->filterTable('temperature', 'hot')->callAction('exportAll');

        $download = data_get($page->effects, 'download');
        $this->assertNotNull($download, 'a file was sent');
        $this->assertStringStartsWith('leads-', $download['name']);
        $csv = base64_decode($download['content']);
        $this->assertStringContainsString('hot@acme.test', $csv);
        $this->assertStringNotContainsString('cold@acme.test', $csv);
    }

    public function test_the_campaign_shows_on_the_lead_list_and_edit_page(): void
    {
        $this->actingAs($this->admin());
        $lead = $this->lead(['campaign' => 'shopify_cin7']);

        Livewire::test(ListLeads::class)->assertTableColumnStateSet('campaign', 'shopify_cin7', $lead);
        Livewire::test(EditLead::class, ['record' => $lead->id])->assertSchemaStateSet(['campaign' => 'shopify_cin7']);
    }

    public function test_selected_leads_can_be_exported_on_their_own(): void
    {
        $this->actingAs($this->admin());
        $a = $this->lead(['email' => 'a@acme.test']);
        $this->lead(['email' => 'b@acme.test']);

        $page = Livewire::test(ListLeads::class)->callTableBulkAction('export', [$a->id]);

        $csv = base64_decode((string) data_get($page->effects, 'download.content'));
        $this->assertStringContainsString('a@acme.test', $csv);
        $this->assertStringNotContainsString('b@acme.test', $csv);
        $this->assertSame(2, Lead::count(), 'exporting changes nothing');
    }
}
