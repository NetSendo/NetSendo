<?php

namespace App\Models;

use App\Services\Brain\Tools\Enums\ConnectionAuth;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A tool server the account owner has connected to NetSendo Brain. */
class BrainConnection extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'url',
        'auth',
        'status',
        'scopes',
        'granted_scopes',
        'access_token',
        'refresh_token',
        'oauth_client_secret',
        'oauth_client_id',
        'oauth_client_source',
        'token_expires_at',
        'auth_server',
        'server_info',
        'consecutive_failures',
        'last_error',
        'last_used_at',
        'tools_synced_at',
        'paused_at',
    ];

    protected $attributes = [
        'status' => 'pending',
        'consecutive_failures' => 0,
    ];

    protected $casts = [
        'auth' => ConnectionAuth::class,
        'status' => ConnectionStatus::class,
        'scopes' => 'array',
        'granted_scopes' => 'array',
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'oauth_client_secret' => 'encrypted',
        'token_expires_at' => 'datetime',
        'auth_server' => 'array',
        'server_info' => 'array',
        'consecutive_failures' => 'integer',
        'last_used_at' => 'datetime',
        'tools_synced_at' => 'datetime',
        'paused_at' => 'datetime',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
        'oauth_client_secret',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tools(): HasMany
    {
        return $this->hasMany(BrainConnectionTool::class);
    }

    /** Connections of one account owner. */
    public function scopeForOwner(Builder $q, int $userId): Builder
    {
        return $q->where('user_id', $userId);
    }

    /** The host of the server, safe to show: the rest of the address may hold a key. */
    public function host(): string
    {
        return (string) parse_url((string) $this->url, PHP_URL_HOST);
    }

    public function isUsable(): bool
    {
        return $this->status === ConnectionStatus::Connected;
    }

    /** Held back by the owner: Brain does not use its tools, the connection stays. */
    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }
}
