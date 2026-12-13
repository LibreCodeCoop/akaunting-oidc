<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Oidc\Domain\Protocol;
use Modules\Oidc\Domain\Sessions;
use Modules\Oidc\Models\Identity;
use Modules\Oidc\Models\Provider;
use Modules\Oidc\Support\Audit;
use Throwable;

final class DisableIdentity extends Command
{
    protected $signature = 'oidc:disable {provider} {subject} {user-id : Expected native user ID}';
    protected $description = 'Disable an exact federated identity and revoke its OIDC sessions (use an audited operator shell).';

    public function handle(Sessions $sessions): int
    {
        try {
            $slug = $this->argument('provider');
            $subject = Protocol::subject($this->argument('subject'));
            $userId = filter_var($this->argument('user-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$userId || !is_string($slug) || $slug === '') {
                return self::FAILURE;
            }

            $count = DB::transaction(static function () use ($slug, $subject, $userId, $sessions): int {
                // Serialize with authentication and admin changes; never create a link.
                $provider = Provider::where('slug', $slug)->lockForUpdate()->first();
                if (!$provider || $provider->slug !== $slug) {
                    throw new \RuntimeException('Unknown provider');
                }
                $identity = Identity::where('identity_hash', Identity::key($provider->issuer, $subject))
                    ->where('provider_id', $provider->id)->lockForUpdate()->first();
                if (!$identity || $identity->subject !== $subject || $identity->user_id !== $userId) {
                    throw new \RuntimeException('Identity mismatch');
                }
                $changed = $identity->enabled;
                if ($changed) {
                    $identity->enabled = false;
                    $identity->save();
                }
                $count = $sessions->revokeIdentity((int) $identity->id);
                if ($changed || $count > 0) {
                    // The caller is an OS operator, not an authenticated Akaunting user.
                    // Do not forge a native actor ID; correlate with the operator execution log.
                    Audit::record('identity_disabled_cli', 'success', (int) $provider->id, $userId);
                }
                return $count;
            });
        } catch (Throwable) {
            $this->error('Identity not disabled. Verify provider, subject, user ID and database availability.');
            return self::FAILURE;
        }
        $this->info("OIDC identity disabled; sessions revoked: $count.");
        return self::SUCCESS;
    }
}
