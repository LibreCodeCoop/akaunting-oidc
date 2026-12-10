<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class Prune extends Command
{
    protected $signature = 'oidc:prune';
    protected $description = 'Remove expired OIDC attempts, replay markers, tokens and old audit records.';

    public function handle(): int
    {
        if (!Schema::hasTable('oidc_providers')) {
            return self::SUCCESS;
        }
        $retention = max(30, min(365, (int) config('oidc.audit_retention_days', 90)));
        $attempts = DB::table('oidc_attempts')->where('expires_at', '<=', now())->delete();
        $replays = DB::table('oidc_logout_replays')->where('expires_at', '<=', now())->delete();
        $sessions = DB::table('oidc_sessions')->where('expires_at', '<=', now())
            ->update(['id_token' => null, 'access_token' => null]);
        DB::table('oidc_sessions')->where('expires_at', '<', now()->subDays($retention))->delete();
        $audit = DB::table('oidc_audit_events')->where('created_at', '<', now()->subDays($retention))->delete();
        $this->info("Expired attempts: $attempts; replay markers: $replays; expired session rows: $sessions; old audit records: $audit.");
        return self::SUCCESS;
    }
}
