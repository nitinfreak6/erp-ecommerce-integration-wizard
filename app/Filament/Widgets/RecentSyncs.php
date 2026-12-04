<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\SyncSessions\SyncSessionResource;
use App\Models\SyncRun;
use App\Models\SyncSession;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** The latest syncs: who ran them, from which system to which, and how they went. */
class RecentSyncs extends TableWidget
{
    private const SHOWN = 8;

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Recent syncs';

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => SyncSession::query()
                // Only syncs that belong to somebody: an untouched first screen is not worth a row.
                ->whereNotNull('user_id')
                ->with(['user', 'sourcePlatform', 'targetPlatform', 'runs'])
                ->orderByDesc('last_activity_at')->orderByDesc('id')
                ->limit(self::SHOWN))
            ->paginated(false)
            ->columns([
                TextColumn::make('user.email')->label('Who')
                    ->description(fn (SyncSession $record) => $record->user?->name),
                TextColumn::make('flow')->label('From → To')
                    ->state(fn (SyncSession $record) => ($record->sourcePlatform?->name ?? '?').' → '.($record->targetPlatform?->name ?? '?')),
                TextColumn::make('result')->badge()
                    ->state(fn (SyncSession $record) => self::result($record)[0])
                    ->color(fn (SyncSession $record) => self::result($record)[1]),
                TextColumn::make('last_activity_at')->label('When')->since()->dateTimeTooltip('d M Y, H:i'),
            ])
            ->recordUrl(fn (SyncSession $record) => SyncSessionResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('No syncs yet')
            ->emptyStateDescription('They appear here as soon as a visitor starts one.');
    }

    /**
     * How a sync went, in a few words, from its real runs (a dry run moves nothing, so it never counts).
     *
     * @return array{0:string,1:string} the words and the badge colour
     */
    public static function result(SyncSession $session): array
    {
        $live = $session->runs->where('mode', SyncRun::MODE_LIVE);

        if ($live->isEmpty()) {
            if ($session->status === SyncSession::STATUS_BLOCKED) {
                return ['Asked for engineer help', 'warning'];
            }

            return [$session->runs->isEmpty() ? 'Not run yet' : 'Dry run only', 'gray'];
        }
        if ($live->contains(fn (SyncRun $r) => in_array($r->status, [SyncRun::STATUS_QUEUED, SyncRun::STATUS_RUNNING], true))) {
            return ['Running', 'info'];
        }

        $updated = \App\Models\SyncRunRecord::whereIn('sync_run_id', $live->pluck('id'))->where('status', \App\Models\SyncRunRecord::STATUS_UPDATED)->count();
        $words = number_format((int) $live->sum('created')).' created · '.($updated > 0 ? number_format($updated).' updated · ' : '').number_format((int) $live->sum('skipped')).' existed';
        $failed = (int) $live->sum('failed');
        $stopped = $live->where('status', SyncRun::STATUS_FAILED)->count();

        if ($stopped > 0) {
            return [$words.' · did not finish', 'danger'];
        }

        return $failed > 0 ? [$words.' · '.number_format($failed).' to fix', 'warning'] : [$words, 'success'];
    }
}
