<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_VISITOR = 'visitor';
    public const ROLE_ADMIN = 'admin';

    /**
     * Role is deliberately NOT mass assignable: visitor sign-up must never be
     * able to set it. Set it explicitly (see the admin seeder / Filament).
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'company',
        'job_title',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'web_session_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->isAdmin();
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    public function syncSessions(): HasMany
    {
        return $this->hasMany(SyncSession::class);
    }
}
