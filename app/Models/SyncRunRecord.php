<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncRunRecord extends Model
{
    public const STATUS_CREATED = 'created';
    public const STATUS_WOULD_CREATE = 'would_create';
    /** An existing record that was changed, or would be: only when the visitor asked for updates. */
    public const STATUS_UPDATED = 'updated';
    public const STATUS_WOULD_UPDATE = 'would_update';
    public const STATUS_SKIPPED_DUPLICATE = 'skipped_duplicate';
    public const STATUS_FAILED = 'failed';
    public const STATUS_DEFERRED = 'deferred';

    protected $fillable = [
        'sync_run_id', 'source_ref', 'match_key', 'target_ref', 'status', 'message', 'payload',
    ];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    /**
     * The record's id in the system it came from, as a person would look it up there. Some connectors add to it to
     * tell lines apart ("<product>|<location>", "kit:<id>"), and some ids are long paths: only the id is shown.
     */
    public function sourceId(): string
    {
        $id = \Illuminate\Support\Str::before((string) $this->source_ref, '|');

        return \Illuminate\Support\Str::afterLast(\Illuminate\Support\Str::after($id, 'kit:'), '/');
    }

    /** The id it has where it was moved to. Empty when nothing was created. */
    public function targetId(): string
    {
        return \Illuminate\Support\Str::afterLast((string) $this->target_ref, '/');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class, 'sync_run_id');
    }
}
