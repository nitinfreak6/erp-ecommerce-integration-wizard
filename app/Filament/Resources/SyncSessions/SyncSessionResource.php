<?php

namespace App\Filament\Resources\SyncSessions;

use App\Filament\Resources\SyncSessions\Pages\ListSyncSessions;
use App\Filament\Resources\SyncSessions\Pages\ViewSyncSession;
use App\Filament\Resources\SyncSessions\Schemas\SyncSessionInfolist;
use App\Filament\Resources\SyncSessions\Tables\SyncSessionsTable;
use App\Models\SyncSession;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/** Read-only: a visitor's wizard progress and results. Credentials are never shown. */
class SyncSessionResource extends Resource
{
    protected static ?string $model = SyncSession::class;

    protected static ?string $modelLabel = 'sync session';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 3;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return SyncSessionInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SyncSessionsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSyncSessions::route('/'),
            'view' => ViewSyncSession::route('/{record}'),
        ];
    }
}
