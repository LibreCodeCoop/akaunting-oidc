<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Support;

use Illuminate\Support\Facades\DB;

final class Audit
{
    public static function record(string $event, string $result, ?int $provider = null, ?int $user = null, ?int $actor = null): void
    {
        DB::table('oidc_audit_events')->insert([
            'event' => substr($event, 0, 64), 'result' => substr($result, 0, 32),
            'provider_id' => $provider, 'user_id' => $user, 'actor_id' => $actor,
            'created_at' => now(),
        ]);
    }
}
