<?php

namespace App\Filament\Resources\SyncSessions\Tables;

use App\Http\Controllers\WizardController;
use App\Models\SyncSession;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class SyncSessionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['user', 'sourcePlatform', 'targetPlatform']))
            ->defaultSort('last_activity_at', 'desc')
            ->columns([
                TextColumn::make('user.email')->label('Visitor')->searchable()->placeholder('Not signed up yet'),
                TextColumn::make('sourcePlatform.name')->label('From'),
                TextColumn::make('targetPlatform.name')->label('To'),
                TextColumn::make('entities')->label('Data')->badge()->separator(',')->wrap()
                    ->formatStateUsing(fn (string $state) => WizardController::ENTITIES[trim($state)] ?? $state),
                TextColumn::make('current_step')->label('Step')->suffix(' / 7')->sortable(),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state) => ucfirst(str_replace('_', ' ', $state)))
                    ->color(fn (string $state) => match ($state) {
                        SyncSession::STATUS_COMPLETED => 'success',
                        SyncSession::STATUS_BLOCKED => 'danger',
                        SyncSession::STATUS_ABANDONED => 'gray',
                        default => 'warning',
                    }),
                TextColumn::make('last_activity_at')->label('Last active')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    'in_progress' => 'In progress', 'completed' => 'Completed',
                    'abandoned' => 'Abandoned', 'blocked' => 'Blocked',
                ]),
            ])
            ->recordActions([ViewAction::make()->iconButton()]);
    }
}
