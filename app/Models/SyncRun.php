<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SyncRun extends Model
{
    public const MODE_DRY_RUN = 'dry_run';
    public const MODE_LIVE = 'live';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'sync_session_id', 'entity', 'mode', 'round', 'status',
        'total', 'created', 'skipped', 'failed', 'error', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(SyncSession::class, 'sync_session_id');
    }

    public function records(): HasMany
    {
        return $this->hasMany(SyncRunRecord::class);
    }
}
