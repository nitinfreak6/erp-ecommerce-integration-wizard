<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Platform extends Model
{
    public const TYPE_ERP = 'erp';
    public const TYPE_ECOM = 'ecom';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMING_SOON = 'coming_soon';
    public const STATUS_HIDDEN = 'hidden';

    protected $fillable = [
        'slug', 'name', 'type', 'status', 'sort_order', 'entities', 'mapping_defaults',
    ];

    protected function casts(): array
    {
        return [
            'entities' => 'array',
            'mapping_defaults' => 'array',
        ];
    }

    /** Everything the visitor can see in step 1 (active + coming soon). */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_COMING_SOON])
            ->orderBy('sort_order');
    }

    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}
