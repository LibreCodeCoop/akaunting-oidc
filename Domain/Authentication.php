<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Domain;

use Illuminate\Support\Facades\DB;
use Modules\Oidc\Models\Identity;
use Modules\Oidc\Models\Provider;
use Modules\Oidc\Support\Audit;
use Modules\Oidc\Support\Denied;

final class Authentication
{
    public function __construct(private readonly NativeUsers $users, private readonly Sessions $sessions)
    {
    }

    public function resolve(Provider $provider, array $claims): array
    {
        return DB::transaction(function () use ($provider, $claims): array {
            $current = Provider::whereKey($provider->id)->lockForUpdate()->first();
            if (!$current || !$current->enabled || $current->revision !== $provider->revision) {
                throw new Denied('provider_changed');
            }
            $subject = Protocol::subject($claims['subject'] ?? null);
            $hash = Identity::key($current->issuer, $subject);
            $identity = Identity::where('identity_hash', $hash)->lockForUpdate()->first();
            if ($identity !== null) {
                if ((int) $identity->provider_id !== (int) $current->id || $identity->subject !== $subject || !$identity->enabled) {
                    throw new Denied('identity_denied');
                }
                $user = $this->users->find($identity->user_id);
            } else {
                $user = $this->users->provision($current, $claims);
                $identity = Identity::create([
                    'provider_id' => $current->id, 'user_id' => $user->getAuthIdentifier(),
                    'subject' => $subject, 'identity_hash' => $hash, 'enabled' => true, 'oidc_only' => true,
                ]);
                Audit::record('provision', 'success', (int) $current->id, (int) $user->getAuthIdentifier());
            }
            if (!$this->users->eligible($user)) {
                throw new Denied('account_denied');
            }
            $landing = $this->users->landing($user);
            // A landing route must be a local path, not a host or an external URL.
            if (!str_starts_with($landing, '/') || str_starts_with($landing, '//') || str_contains($landing, '\\')) {
                throw new Denied('invalid_landing');
            }
            $session = $this->sessions->create($current, $identity, $claims);
            Audit::record('login', 'success', (int) $current->id, (int) $user->getAuthIdentifier());
            return [$user, $session, $landing];
        });
    }
}
