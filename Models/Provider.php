<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Models;

use Illuminate\Database\Eloquent\Model;

final class Provider extends Model
{
    protected $table = 'oidc_providers';
    protected $guarded = ['id', 'revision', 'registration_hash'];
    protected $hidden = ['client_secret'];
    protected $casts = [
        'client_secret' => 'encrypted',
        'endpoint_origins' => 'array',
        'required_groups' => 'array',
        'group_mapping' => 'array',
        'enabled' => 'boolean',
        'rp_logout' => 'boolean',
        'backchannel_logout' => 'boolean',
        'revoke_tokens' => 'boolean',
        'auto_provision' => 'boolean',
        'revision' => 'integer',
        'max_age' => 'integer',
        'session_seconds' => 'integer',
        'provisioner_id' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $provider): void {
            $provider->registration_hash = hash('sha256', json_encode([$provider->issuer, $provider->client_id], JSON_THROW_ON_ERROR));
        });
        static::updating(function (self $provider): void {
            if ($provider->isDirty(['slug', 'issuer', 'client_id', 'registration_hash'])) {
                throw new \Modules\Oidc\Support\Denied('immutable_provider');
            }
        });
    }

    public function identities()
    {
        return $this->hasMany(Identity::class);
    }
}
