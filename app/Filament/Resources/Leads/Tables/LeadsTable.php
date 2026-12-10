<?php

namespace App\Filament\Resources\Leads\Tables;

use App\Services\LeadExport;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Illuminate\Database\Eloquent\Collection;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class LeadsTable
{
    public const WARNING = 'This permanently deletes the lead, their visitor account, and every sync they started with its results and any saved connection details. It cannot be undone. If they had unsubscribed from emails, that choice is deleted too.';

    /** Used on the list and on the edit page. */
    public static function eraseAction(): Action
    {
        return Action::make('erase')
            ->label('Delete')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Delete this lead?')
            ->modalDescription(self::WARNING)
            ->modalSubmitActionLabel('Delete')
            ->successNotificationTitle('Lead deleted')
            ->action(function (Action $action, $record) {
                $record->erase();
                $action->success();
            });
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable(['name', 'company'])
                    ->description(fn ($record) => $record->company),
                TextColumn::make('email')->searchable()->copyable(),
                TextColumn::make('campaign')->placeholder('None')->searchable()->sortable(),
                TextColumn::make('temperature')->badge()
                    ->color(fn (?string $state) => match ($state) {
                        'hot' => 'danger',
                        'warm' => 'warning',
                        'cold' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('score')->sortable(),
                TextColumn::make('status')->badge()->sortable()
                    ->formatStateUsing(fn (string $state) => ucfirst(str_replace('_', ' ', $state))),
                IconColumn::make('needs_support')->boolean()->label('Help'),
                TextColumn::make('created_at')->label('Created')->date('d M Y')
                    ->dateTimeTooltip('d M Y, H:i')->sortable(),
            ])
            ->filters([
                SelectFilter::make('temperature')->options(['hot' => 'Hot', 'warm' => 'Warm', 'cold' => 'Cold']),
                SelectFilter::make('status')->options([
                    'new' => 'New', 'waitlist' => 'Waitlist', 'support_requested' => 'Support requested',
                    'over_limit' => 'Over free limit', 'engaged' => 'Engaged', 'quote_requested' => 'Quote requested',
                    'call_requested' => 'Call requested', 'converted' => 'Converted',
                ]),
            ])
            ->recordActions([EditAction::make()->iconButton(), self::eraseAction()->iconButton()])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('export')
                        ->label('Export selected (CSV)')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->deselectRecordsAfterCompletion()
                        ->action(fn (Collection $records) => app(LeadExport::class)->download($records)),
                    BulkAction::make('erase')
                        ->label('Delete selected')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Delete these leads?')
                        ->modalDescription(self::WARNING)
                        ->modalSubmitActionLabel('Delete them')
                        ->deselectRecordsAfterCompletion()
                        ->action(fn (Collection $records) => $records->each->erase()),
                ]),
            ]);
    }
}
