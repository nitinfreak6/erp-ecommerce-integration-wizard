<?php

namespace App\Filament\Pages;

use App\Services\WizardSettings;
use BackedEnum;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/** Free limits and lead rules, stored in app_settings (see WizardSettings for defaults). */
class WizardSettingsPage extends Page
{
    protected static ?string $title = 'Limits & lead rules';

    protected static ?string $navigationLabel = 'Limits & lead rules';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.wizard-settings';

    /** @var array<string,mixed> */
    public ?array $data = [];

    public function mount(): void
    {
        $settings = app(WizardSettings::class);

        $this->form->fill([
            'free_limits' => $settings->group('free_limits'),
            'lead_rules' => $settings->group('lead_rules'),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Free limits')
                    ->description('What a visitor can move for free. Limits are enforced on the server before any transfer.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('free_limits.records_per_run')->label('Records per run')->numeric()->minValue(1)->required(),
                        TextInput::make('free_limits.records_per_flow')->label('Records per flow (all runs)')->numeric()->minValue(1)->required(),
                        TextInput::make('free_limits.max_topups_per_lead')->label('Top-ups per lead')->numeric()->minValue(0)->required(),
                        TextInput::make('free_limits.topup_size')->label('Records added by one top-up')->numeric()->minValue(1)->required(),
                        Repeater::make('free_limits.campaigns')->label('Campaign overrides')->columnSpanFull()
                            ->schema([
                                TextInput::make('code')->required()->maxLength(50),
                                TextInput::make('records_per_run')->numeric()->minValue(1)->required(),
                            ])->columns(2)->defaultItems(0)->addActionLabel('Add campaign'),
                    ]),

                Section::make('Lead scoring')
                    ->description('Points added for each signal. A lead is hot or warm when its total reaches the threshold.')
                    ->columns(3)
                    ->schema([
                        TextInput::make('lead_rules.weights.work_email')->label('Work email')->numeric()->required(),
                        TextInput::make('lead_rules.weights.sku_count_500')->label('500+ SKUs')->numeric()->required(),
                        TextInput::make('lead_rules.weights.sku_count_5000')->label('5,000+ SKUs')->numeric()->required(),
                        TextInput::make('lead_rules.weights.orders_500')->label('500+ orders / month')->numeric()->required(),
                        TextInput::make('lead_rules.weights.orders_5000')->label('5,000+ orders / month')->numeric()->required(),
                        TextInput::make('lead_rules.weights.multi_channel')->label('2+ channels')->numeric()->required(),
                        TextInput::make('lead_rules.weights.timeline_now')->label('Timeline: now')->numeric()->required(),
                        TextInput::make('lead_rules.weights.timeline_quarter')->label('Timeline: this quarter')->numeric()->required(),
                        TextInput::make('lead_rules.weights.decision_maker_role')->label('Decision-maker role')->numeric()->required(),
                        TextInput::make('lead_rules.weights.needs_support')->label('Asked for engineer help')->numeric()->required(),
                        TextInput::make('lead_rules.hot_threshold')->label('Hot from (score)')->numeric()->required(),
                        TextInput::make('lead_rules.warm_threshold')->label('Warm from (score)')->numeric()->required()
                            ->rules([
                                fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                    if ((int) $value >= (int) $get('lead_rules.hot_threshold')) {
                                        $fail('Warm must start below the hot score.');
                                    }
                                },
                            ]),
                    ]),

                Section::make('Follow-up routing')->columns(2)->schema([
                    TextInput::make('lead_rules.routing.hot_alert_email')->label('Hot lead alert goes to')->email(),
                    TextInput::make('lead_rules.routing.support_email')->label('Engineer help requests go to')->email(),
                    TextInput::make('lead_rules.routing.sales_email')->label('Quote and call requests go to')->email(),
                    TextInput::make('lead_rules.routing.booking_url')->label('Book a call link')->url()
                        ->helperText('Where "Book a call" sends visitors, for example your Calendly page. Leave empty to just notify the sales address.'),
                    Toggle::make('lead_rules.routing.warm_followup_enabled')->label('Email follow-up for warm leads'),
                    Toggle::make('lead_rules.routing.cold_nurture_enabled')->label('Newsletter nurture for cold leads'),
                ]),
            ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $settings = app(WizardSettings::class);

        $settings->save('free_limits', $state['free_limits']);
        $settings->save('lead_rules', $state['lead_rules']);

        Notification::make()->title('Settings saved')->success()->send();
    }
}
