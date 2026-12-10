<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Support;

final class OriginPolicy
{
    public static function origin(string $url): string
    {
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, chr(92))) {
            throw new Denied('invalid_url');
        }
        $p = parse_url($url);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || !isset($p['host'])
            || isset($p['user'], $p['pass']) || array_key_exists('user', $p)
            || array_key_exists('pass', $p) || array_key_exists('fragment', $p)) {
            throw new Denied('invalid_url');
        }
        $host = strtolower($p['host']);
        if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host)
            || filter_var($host, FILTER_VALIDATE_IP) || preg_match('/^\\d+(?:\\.\\d+)+$/D', $host)) {
            throw new Denied('invalid_host');
        }
        $port = $p['port'] ?? 443;
        if ($port < 1 || $port > 65535) {
            throw new Denied('invalid_port');
        }
        return 'https://' . $host . ($port === 443 ? '' : ':' . $port);
    }

    /** @param list<string> $origins */
    public static function requireAllowed(string $url, array $origins): string
    {
        $origin = self::origin($url);
        if (!in_array($origin, $origins, true)) {
            throw new Denied('untrusted_origin');
        }
        return $url;
    }

    /** @param list<string> $additional @return list<string> */
    public static function providerOrigins(string $issuer, array $additional): array
    {
        $trusted = (array) config('oidc.trusted_origins', []);
        $origins = array_unique([self::origin($issuer), ...$additional]);
        foreach ($origins as $origin) {
            if (self::origin($origin) !== $origin || !in_array($origin, $trusted, true)) {
                throw new Denied('untrusted_origin');
            }
        }
        return array_values($origins);
    }

    public static function baseUrl(): string
    {
        $base = rtrim((string) config('oidc.base_url'), '/');
        self::origin($base);
        if (parse_url($base, PHP_URL_QUERY) !== null) {
            throw new Denied('invalid_base_url');
        }
        return $base;
    }

    public static function callback(string $slug): string
    {
        if (!preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $slug)) {
            throw new Denied('invalid_slug');
        }
        return self::baseUrl() . '/oidc/callback/' . $slug;
    }
}
