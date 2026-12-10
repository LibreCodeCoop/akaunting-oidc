<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Models;

use Illuminate\Database\Eloquent\Model;

final class Identity extends Model
{
    protected $table = 'oidc_identities';
    protected $guarded = ['id'];
    protected $casts = ['enabled' => 'boolean', 'oidc_only' => 'boolean', 'user_id' => 'integer'];

    public static function key(string $issuer, string $subject): string
    {
        return hash('sha256', json_encode([$issuer, $subject], JSON_THROW_ON_ERROR));
    }

    public function provider()
    {
        return $this->belongsTo(Provider::class);
    }
}
