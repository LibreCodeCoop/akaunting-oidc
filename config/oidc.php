<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

return [
    'enabled' => (bool) env('AKAUNTING_OIDC_ENABLED', false),
    'base_url' => env('AKAUNTING_OIDC_BASE_URL', env('APP_URL')),
    'trusted_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('AKAUNTING_OIDC_TRUSTED_ORIGINS', ''))))),
    'admin_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('AKAUNTING_OIDC_ADMIN_IDS', ''))))),
    'recovery_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('AKAUNTING_OIDC_RECOVERY_IDS', ''))))),
    'allow_jit' => (bool) env('AKAUNTING_OIDC_ALLOW_JIT', false),
    'provisioner_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('AKAUNTING_OIDC_PROVISIONER_IDS', ''))))),
    'provision_role_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('AKAUNTING_OIDC_PROVISION_ROLE_IDS', ''))))),
    'attempt_seconds' => 300,
    'audit_retention_days' => 90,
];
