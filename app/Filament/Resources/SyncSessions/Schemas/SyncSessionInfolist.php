<?php

namespace App\Filament\Resources\SyncSessions\Schemas;

use App\Http\Controllers\WizardController;
use App\Models\SyncSession;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class SyncSessionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Flow')->columns(3)->schema([
                TextEntry::make('user.email')->label('Visitor')->placeholder('Not signed up yet'),
                TextEntry::make('sourcePlatform.name')->label('From'),
                TextEntry::make('targetPlatform.name')->label('To'),
                TextEntry::make('entities')->label('Data')->badge()->separator(',')
                    ->formatStateUsing(fn (string $state) => WizardController::ENTITIES[trim($state)] ?? $state),
                TextEntry::make('current_step')->label('Step')->suffix(' / 7'),
                TextEntry::make('status')->badge()
                    ->formatStateUsing(fn (string $state) => ucfirst(str_replace('_', ' ', $state))),
                TextEntry::make('last_activity_at')->dateTime(),
                TextEntry::make('created_at')->dateTime(),
            ]),

            Section::make('Connections')->columns(3)->schema([
                TextEntry::make('source_verified_at')->label('Source verified')->dateTime()->placeholder('Not yet'),
                TextEntry::make('target_verified_at')->label('Target verified')->dateTime()->placeholder('Not yet'),
                // Status only. The stored credentials themselves are never displayed.
                TextEntry::make('credentials_status')->label('Credentials')
                    ->state(fn (SyncSession $r) => $r->credentials_purged_at
                        ? 'Purged '.$r->credentials_purged_at->diffForHumans()
                        : (filled($r->getRawOriginal('source_credentials')) || filled($r->getRawOriginal('target_credentials'))
                            ? 'Stored (encrypted)'
                            : 'None')),
            ]),

            Section::make('Mapping')->schema([
                TextEntry::make('mapping')->state(fn (SyncSession $r) => collect($r->mapping ?? [])
                    ->map(fn ($v, $k) => str($k)->headline().': '.match (true) {
                        is_scalar($v) => $v,
                        $k === 'categories' => implode('; ', array_column((array) $v, 'name')),
                        default => json_encode($v),
                    })
                    ->implode(', '))->placeholder('Not chosen yet'),
            ]),
        ]);
    }
}
