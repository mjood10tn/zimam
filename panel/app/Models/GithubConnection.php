<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A GitHub App this panel made for one account (v1.2.0). Its private key and
 * webhook secret are stored encrypted, since both are needed back.
 */
class GithubConnection extends Model
{
    protected $fillable = [
        'app_id', 'client_id', 'slug', 'html_url', 'account_id', 'account_login', 'account_type',
        'private_key', 'webhook_secret', 'installation_id', 'repository_selection', 'suspended_at', 'checked_at',
    ];

    protected $hidden = ['private_key', 'webhook_secret'];

    protected function casts(): array
    {
        return [
            'app_id' => 'integer',
            'account_id' => 'integer',
            'installation_id' => 'integer',
            'private_key' => 'encrypted',
            'webhook_secret' => 'encrypted',
            'suspended_at' => 'immutable_datetime',
            'checked_at' => 'immutable_datetime',
        ];
    }
}
