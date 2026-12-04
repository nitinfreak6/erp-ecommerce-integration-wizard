<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Lead extends Model
{
    public const STATUS_NEW = 'new';
    public const STATUS_WAITLIST = 'waitlist';
    public const STATUS_SUPPORT = 'support_requested';
    public const STATUS_OVER_LIMIT = 'over_limit';
    public const STATUS_ENGAGED = 'engaged';
    public const STATUS_QUOTE = 'quote_requested';
    public const STATUS_CALL = 'call_requested';
    public const STATUS_CONVERTED = 'converted';

    protected $fillable = [
        'user_id', 'name', 'email', 'company', 'job_title',
        'sku_count', 'monthly_orders', 'channels', 'timeline',
        'score', 'temperature', 'status', 'waitlist_platform',
        'topup_records', 'needs_support', 'campaign',
    ];

    protected function casts(): array
    {
        return [
            'channels' => 'array',
            'needs_support' => 'boolean',
            'hot_alert_sent_at' => 'datetime',
            'followup_sent_at' => 'datetime',
            'scored_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function syncSessions(): HasMany
    {
        return $this->hasMany(SyncSession::class);
    }

    /**
     * Delete this person from the system: the lead, their visitor account, and every sync of theirs with its
     * results (and any connection details still held). An admin account is never deleted, only the lead.
     */
    public function erase(): void
    {
        DB::transaction(function () {
            $user = $this->user;

            SyncSession::query()
                ->where('lead_id', $this->id)
                ->when($user, fn ($q) => $q->orWhere('user_id', $user->id))
                ->get()
                ->each(fn (SyncSession $session) => $session->delete());   // runs and their records go with it

            $this->delete();

            if ($user && ! $user->isAdmin()) {
                $user->delete();
            }
        });
    }
}
