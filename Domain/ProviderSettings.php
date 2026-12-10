<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Domain;

use Illuminate\Support\Facades\Validator;
use Modules\Oidc\Models\Provider;
use Modules\Oidc\Support\Denied;
use Modules\Oidc\Support\OriginPolicy;

final class ProviderSettings
{
    public static function parse(array $input, ?Provider $existing = null): array
    {
        $data = Validator::make($input, [
            'slug' => ['required', 'string', 'regex:/^[a-z][a-z0-9-]{0,63}$/D'],
            'label' => 'required|string|max:120',
            'button_text' => 'nullable|string|max:120',
            'icon' => 'required|in:key,cloud,shield,account',
            'issuer' => 'required|string|max:2048',
            'discovery_url' => 'nullable|string|max:2048',
            'client_id' => 'required|string|max:255',
            'client_secret' => ($existing === null ? 'required' : 'nullable') . '|string|max:4096',
            'auth_method' => 'required|in:client_secret_basic,client_secret_post',
            'signing_alg' => 'required|in:' . implode(',', Protocol::ALGORITHMS),
            'scopes' => 'required|string|max:500',
            'endpoint_origins' => 'nullable|string|max:8192',
            'group_claim' => ['required', 'string', 'regex:/^[A-Za-z][A-Za-z0-9_.:-]{0,99}$/D'],
            'required_groups' => 'nullable|string|max:8192',
            'required_acr' => 'nullable|string|max:255',
            'max_age' => 'nullable|integer|min:0|max:86400',
            'session_seconds' => 'required|integer|min:300|max:86400',
            'provisioner_id' => 'nullable|integer|min:1',
            'group_mapping' => 'nullable|string|max:32768',
            'enabled' => 'sometimes|boolean',
            'rp_logout' => 'sometimes|boolean',
            'backchannel_logout' => 'sometimes|boolean',
            'revoke_tokens' => 'sometimes|boolean',
            'auto_provision' => 'sometimes|boolean',
        ]);
        if ($data->fails()) {
            throw new Denied('invalid_settings');
        }
        $value = $data->validated();
        if (parse_url($value['issuer'], PHP_URL_QUERY) !== null || trim($value['label']) === '') {
            throw new Denied('invalid_settings');
        }
        if ($existing !== null && ($existing->slug !== $value['slug'] || $existing->issuer !== $value['issuer']
            || $existing->client_id !== $value['client_id'])) {
            // A new issuer/client registration is a new identity namespace.
            throw new Denied('immutable_provider');
        }
        $value['endpoint_origins'] = self::lines($value['endpoint_origins'] ?? '');
        $origins = OriginPolicy::providerOrigins($value['issuer'], $value['endpoint_origins']);
        $value['discovery_url'] = $value['discovery_url'] ?? rtrim($value['issuer'], '/') . '/.well-known/openid-configuration';
        OriginPolicy::requireAllowed($value['discovery_url'], $origins);
        OriginPolicy::callback($value['slug']);
        $scopes = preg_split('/\s+/', trim($value['scopes']), -1, PREG_SPLIT_NO_EMPTY);
        if (!$scopes || !in_array('openid', $scopes, true) || in_array('offline_access', $scopes, true)) {
            throw new Denied('invalid_scopes');
        }
        foreach ($scopes as $scope) {
            if (!preg_match('/^[\x21\x23-\x5b\x5d-\x7e]+$/D', $scope)) {
                throw new Denied('invalid_scopes');
            }
        }
        $value['scopes'] = implode(' ', array_unique($scopes));
        $value['required_groups'] = Protocol::groups(self::lines($value['required_groups'] ?? ''));
        $value['group_mapping'] = self::mapping($value['group_mapping'] ?? '');
        $value['button_text'] = $value['button_text'] ?? null;
        $value['max_age'] = isset($value['max_age']) ? (int) $value['max_age'] : null;
        $value['session_seconds'] = (int) $value['session_seconds'];
        $value['required_acr'] = $value['required_acr'] ?? null;
        $value['provisioner_id'] = isset($value['provisioner_id']) ? (int) $value['provisioner_id'] : null;
        foreach (['enabled', 'rp_logout', 'backchannel_logout', 'revoke_tokens', 'auto_provision'] as $flag) {
            $value[$flag] = (bool) ($value[$flag] ?? false);
        }
        if ($value['auto_provision'] && (!config('oidc.allow_jit') || !$value['group_mapping']
            || !in_array($value['provisioner_id'], (array) config('oidc.provisioner_ids'), true))) {
            throw new Denied('provision_mapping_denied');
        }
        if ($value['auto_provision']) {
            foreach ($value['group_mapping'] as $rule) {
                if (!in_array($rule['role_id'], (array) config('oidc.provision_role_ids'), true)) {
                    throw new Denied('role_denied');
                }
            }
        }
        if (!isset($value['client_secret']) || $value['client_secret'] === '') {
            unset($value['client_secret']);
        }
        return $value;
    }

    private static function lines(string $text): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $text)), fn ($s) => $s !== '')));
    }

    public static function mapping(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }
        try {
            $rules = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new Denied('invalid_mapping');
        }
        if (!is_array($rules) || !array_is_list($rules) || count($rules) > 100) {
            throw new Denied('invalid_mapping');
        }
        $seen = [];
        foreach ($rules as &$rule) {
            if (!is_array($rule) || count($rule) !== 3 || !is_string($rule['group'] ?? null)
                || !is_int($rule['role_id'] ?? null) || $rule['role_id'] < 1
                || !is_array($rule['company_ids'] ?? null) || !array_is_list($rule['company_ids'])
                || !$rule['company_ids'] || count($rule['company_ids']) > 100
                || in_array($rule['group'], $seen, true)) {
                throw new Denied('invalid_mapping');
            }
            Protocol::groups([$rule['group']]);
            foreach ($rule['company_ids'] as $id) {
                if (!is_int($id) || $id < 1) {
                    throw new Denied('invalid_mapping');
                }
            }
            $rule['company_ids'] = array_values(array_unique($rule['company_ids']));
            $seen[] = $rule['group'];
        }
        unset($rule);
        return $rules;
    }
}
