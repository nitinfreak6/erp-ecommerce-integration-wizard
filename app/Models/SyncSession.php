<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SyncSession extends Model
{
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_ABANDONED = 'abandoned';
    public const STATUS_BLOCKED = 'blocked';

    protected $fillable = [
        'user_id', 'lead_id', 'source_platform_id', 'target_platform_id', 'entities',
        'current_step', 'status', 'mapping', 'selection', 'last_activity_at', 'saved_at',
    ];

    /** Never serialise credentials or the resume token. */
    protected $hidden = ['source_credentials', 'target_credentials', 'resume_token'];

    protected static function booted(): void
    {
        static::creating(function (self $session) {
            $session->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'entities' => 'array',
            'mapping' => 'array',
            'selection' => 'array',
            // Encrypted at rest with APP_KEY.
            'source_credentials' => 'encrypted:array',
            'target_credentials' => 'encrypted:array',
            'source_verified_at' => 'datetime',
            'target_verified_at' => 'datetime',
            'reminder_1h_sent_at' => 'datetime',
            'reminder_24h_sent_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'saved_at' => 'datetime',
            'credentials_purged_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function sourcePlatform(): BelongsTo
    {
        return $this->belongsTo(Platform::class, 'source_platform_id');
    }

    public function targetPlatform(): BelongsTo
    {
        return $this->belongsTo(Platform::class, 'target_platform_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(SyncRun::class);
    }

    /**
     * Wipe stored credentials once they are no longer needed. A sync that is still
     * open goes back to the connection steps, so the visitor reconnects on return.
     */
    public function purgeCredentials(): void
    {
        $values = [
            'source_credentials' => null,
            'target_credentials' => null,
            'credentials_purged_at' => now(),
        ];

        if ($this->status === self::STATUS_IN_PROGRESS) {
            $values += [
                'source_verified_at' => null,
                'target_verified_at' => null,
                'current_step' => min((int) $this->current_step, 3),
            ];
        }

        $this->forceFill($values)->save();
    }
}
