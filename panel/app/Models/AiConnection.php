<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One AI tool the owner approved: its OAuth client and its Read and Write boxes (D8). */
class AiConnection extends Model
{
    protected $fillable = [
        'oauth_client_id', 'user_id', 'name', 'return_host', 'permissions',
        'approved_at', 'last_used_at', 'last_used_ip', 'disconnected_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'permissions' => 'array',
            'approved_at' => 'immutable_datetime',
            'last_used_at' => 'immutable_datetime',
            'disconnected_at' => 'immutable_datetime',
        ];
    }

    /** The tools that are still connected. */
    public function scopeConnected(Builder $query): void
    {
        $query->whereNull('disconnected_at');
    }

    /** The changes this tool asked for. */
    public function requests(): HasMany
    {
        return $this->hasMany(AiRequest::class);
    }
}
