<?php

namespace App\Filament\Resources\Leads\Schemas;

use App\Http\Controllers\WizardController;
use App\Models\Lead;
use App\Services\WizardSettings;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class LeadForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Contact (from the wizard)')->columns(2)->schema([
                TextInput::make('name')->disabled(),
                TextInput::make('email')->disabled(),
                TextInput::make('company')->disabled(),
                TextInput::make('job_title')->label('Role')->disabled(),
                TextInput::make('campaign')->placeholder('None')->disabled(),
            ]),

            // What the visitor answered on the About you screen, in the same words. Shown only: a disabled field
            // is never saved, so the readable wording cannot overwrite the stored answers.
            Section::make('Business details')->columns(2)->schema([
                TextInput::make('sku_count')->label('Products they sell (about)')->placeholder('Not answered')->disabled(),
                TextInput::make('monthly_orders')->label('Orders a month (about)')->placeholder('Not answered')->disabled(),
                TagsInput::make('channels')->label('Where they sell')->disabled()
                    ->placeholder(fn ($state) => blank($state) ? 'Not answered' : ' ')
                    ->formatStateUsing(fn (?array $state) => array_map(fn ($c) => WizardController::CHANNELS[$c] ?? $c, $state ?? [])),
                TextInput::make('timeline')->label('Wants it running')->placeholder('Not answered')->disabled()
                    ->formatStateUsing(fn (?string $state) => $state === null ? null : (WizardController::TIMELINES[$state] ?? $state)),
            ]),

            Section::make('Scoring and follow-up')->columns(2)->schema([
                TextInput::make('score')->disabled(),
                TextInput::make('temperature')->disabled(),
                Select::make('status')->options([
                    Lead::STATUS_NEW => 'New',
                    Lead::STATUS_WAITLIST => 'Waitlist',
                    Lead::STATUS_SUPPORT => 'Support requested',
                    Lead::STATUS_OVER_LIMIT => 'Over free limit',
                    Lead::STATUS_ENGAGED => 'Engaged',
                    Lead::STATUS_QUOTE => 'Quote requested',
                    Lead::STATUS_CALL => 'Call requested',
                    Lead::STATUS_CONVERTED => 'Converted',
                ])->required(),
                Toggle::make('needs_support')->label('Needs engineer help'),
                TextInput::make('topup_records')
                    ->label('Extra free records granted')
                    ->numeric()->minValue(0)
                    ->step(fn () => max(1, (int) app(WizardSettings::class)->get('free_limits.topup_size', 50)))
                    ->helperText('Added on top of the free limit for this lead.'),
            ]),
        ]);
    }
}
