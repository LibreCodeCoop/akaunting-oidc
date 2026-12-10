<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Domain;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Oidc\Models\Identity;
use Modules\Oidc\Models\OidcSession;
use Modules\Oidc\Models\Provider;
use Modules\Oidc\Support\Denied;

final class Sessions
{
    public const MARKER = 'akaunting_oidc_session';

    public function create(Provider $provider, Identity $identity, array $claims): OidcSession
    {
        return OidcSession::create([
            'id' => (string) Str::uuid(), 'identity_id' => $identity->id,
            'provider_id' => $provider->id, 'user_id' => $identity->user_id,
            'subject_hash' => $identity->identity_hash,
            'sid_hash' => $claims['sid'] === null ? null : hash('sha256', $claims['sid']),
            'provider_revision' => $provider->revision,
            'expires_at' => now()->addSeconds($provider->session_seconds),
            'id_token' => $claims['id_token'], 'access_token' => $claims['access_token'],
        ]);
    }

    public function valid(string $id, int $userId): bool
    {
        if (!Str::isUuid($id) || !(bool) config('oidc.enabled')) {
            return false;
        }
        $session = OidcSession::with(['identity', 'provider'])->find($id);
        return $session !== null && $session->user_id === $userId
            && $session->revoked_at === null && $session->expires_at->isFuture()
            && $session->identity !== null && $session->identity->enabled
            && $session->identity->user_id === $userId
            && (int) $session->identity->provider_id === (int) $session->provider_id
            && $session->provider !== null && $session->provider->enabled
            && $session->provider_revision === $session->provider->revision;
    }

    public function revoke(string $id): void
    {
        if (Str::isUuid($id)) {
            OidcSession::whereKey($id)->whereNull('revoked_at')->update([
                'revoked_at' => now(), 'id_token' => null, 'access_token' => null,
            ]);
        }
    }

    public function revokeIdentity(int $identityId): int
    {
        return OidcSession::where('identity_id', $identityId)->whereNull('revoked_at')->update([
            'revoked_at' => now(), 'id_token' => null, 'access_token' => null,
        ]);
    }

    public function revokeProvider(int $providerId): int
    {
        return OidcSession::where('provider_id', $providerId)->whereNull('revoked_at')->update([
            'revoked_at' => now(), 'id_token' => null, 'access_token' => null,
        ]);
    }

    public function backchannel(Provider $provider, array $claims): int
    {
        return DB::transaction(static function () use ($provider, $claims): int {
            // Hold the same provider lock as authentication. A replay must
            // never revoke a newly-created session.
            $current = Provider::whereKey($provider->id)->lockForUpdate()->first();
            if (!$current || !$current->enabled || !$current->backchannel_logout || $current->revision !== $provider->revision) {
                throw new Denied('provider_changed');
            }
            $key = hash('sha256', json_encode([$provider->issuer, $provider->client_id, $claims['jti']], JSON_THROW_ON_ERROR));
            if (DB::table('oidc_logout_replays')->where('event_hash', $key)->exists()) {
                throw new Denied('logout_replay');
            }
            DB::table('oidc_logout_replays')->insert(['event_hash' => $key, 'expires_at' => now()->addMinutes(10)]);
            $query = OidcSession::where('provider_id', $provider->id)->whereNull('revoked_at');
            if ($claims['subject'] !== null) {
                $query->where('subject_hash', Identity::key($provider->issuer, $claims['subject']));
            }
            if ($claims['sid'] !== null) {
                $query->where('sid_hash', hash('sha256', $claims['sid']));
            }
            return $query->update(['revoked_at' => now(), 'id_token' => null, 'access_token' => null]);
        });
    }
}
