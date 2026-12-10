<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Domain;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Modules\Oidc\Models\Provider;
use Modules\Oidc\Support\Denied;

final class Attempts
{
    public function begin(Provider $provider, string $sessionId): array
    {
        $state = bin2hex(random_bytes(32));
        $parameters = ['state' => $state, 'nonce' => bin2hex(random_bytes(32)), 'code_verifier' => bin2hex(random_bytes(48))];
        $sessionHash = hash('sha256', $sessionId);
        DB::transaction(static function () use ($provider, $parameters, $state, $sessionHash): void {
            DB::table('oidc_attempts')->where('session_hash', $sessionHash)->delete();
            DB::table('oidc_attempts')->insert([
                'state_hash' => hash('sha256', $state), 'session_hash' => $sessionHash,
                'provider_id' => $provider->id, 'provider_revision' => $provider->revision,
                'parameters' => Crypt::encryptString(json_encode($parameters, JSON_THROW_ON_ERROR)),
                'expires_at' => now()->addSeconds((int) config('oidc.attempt_seconds', 300)),
            ]);
        });
        return $parameters;
    }

    public function consume(Provider $provider, string $sessionId, string $state): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $state)) {
            throw new Denied('invalid_state');
        }
        return DB::transaction(static function () use ($provider, $sessionId, $state): array {
            $query = DB::table('oidc_attempts')
                ->where('state_hash', hash('sha256', $state))
                ->where('session_hash', hash('sha256', $sessionId))
                ->where('provider_id', $provider->id)
                ->where('provider_revision', $provider->revision)
                ->where('expires_at', '>', now());
            $row = (clone $query)->lockForUpdate()->first();
            if (!$row || $query->delete() !== 1) {
                throw new Denied('invalid_state');
            }
            $params = json_decode(Crypt::decryptString($row->parameters), true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($params) || !hash_equals($params['state'], $state)) {
                throw new Denied('invalid_state');
            }
            return $params;
        });
    }
}
