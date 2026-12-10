<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Models;

use Illuminate\Database\Eloquent\Model;

final class OidcSession extends Model
{
    protected $table = 'oidc_sessions';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $guarded = [];
    protected $hidden = ['id_token', 'access_token'];
    protected $casts = [
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'id_token' => 'encrypted',
        'access_token' => 'encrypted',
        'user_id' => 'integer',
        'provider_revision' => 'integer',
    ];

    public function identity()
    {
        return $this->belongsTo(Identity::class);
    }

    public function provider()
    {
        return $this->belongsTo(Provider::class);
    }
}
