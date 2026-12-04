<?php

namespace App\Filament\Resources\Platforms\Tables;

use App\Connectors\ConnectorManager;
use App\Http\Controllers\WizardController;
use App\Models\Platform;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PlatformsTable
{
    private const NONE = 'nothing';

    private const NO_CONNECTOR = 'no connector yet';

    /** @return list<string> */
    private static function capability(Platform $platform, string $direction): array
    {
        $capabilities = app(ConnectorManager::class)->capabilities($platform->slug);

        return match (true) {
            $capabilities === null => [self::NO_CONNECTOR],
            $capabilities[$direction] === [] => [self::NONE],
            default => $capabilities[$direction],
        };
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('type')->badge()
                    ->formatStateUsing(fn (string $state) => $state === 'erp' ? 'ERP' : 'E-commerce'),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        Platform::STATUS_ACTIVE => 'On',
                        Platform::STATUS_COMING_SOON => 'Coming soon',
                        default => 'Hidden',
                    })
                    ->color(fn (string $state) => match ($state) {
                        Platform::STATUS_ACTIVE => 'success',
                        Platform::STATUS_COMING_SOON => 'warning',
                        default => 'gray',
                    }),
                // What the connector can really do, read from the connector itself.
                TextColumn::make('can_read')->label('Can read')->badge()
                    ->state(fn (Platform $record) => self::capability($record, 'read'))
                    ->formatStateUsing(fn (string $state) => WizardController::ENTITIES[$state] ?? $state)
                    ->color(fn (string $state) => in_array($state, [self::NONE, self::NO_CONNECTOR], true) ? 'gray' : 'info')
                    ->wrap()
                    ->tooltip('What a visitor can move OUT of this platform.'),
                TextColumn::make('can_write')->label('Can write')->badge()
                    ->state(fn (Platform $record) => self::capability($record, 'write'))
                    ->formatStateUsing(fn (string $state) => WizardController::ENTITIES[$state] ?? $state)
                    ->color(fn (string $state) => in_array($state, [self::NONE, self::NO_CONNECTOR], true) ? 'gray' : 'success')
                    ->wrap()
                    ->tooltip('What a visitor can move INTO this platform.'),
                // The admin's own narrowing (Edit > Data a visitor can sync). Only the overlap with the two columns above is ever offered.
                TextColumn::make('entities')->label('Offered')->badge()->separator(',')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sort_order')->label('Order')->sortable(),
            ])
            ->recordActions([EditAction::make()->iconButton()]);
    }
}
