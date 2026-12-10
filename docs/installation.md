# Installation and operations

## Install safely

Use a disposable staging instance first, with a backup of the application database, application Composer manifests, and APP_KEY. The key is required to decrypt stored OIDC credentials. Keep the native recovery account enabled and test its password before and after installing.

The module requires PHP 8.3+, curl, openssl, GMP and the dependencies in composer.json. Use a reviewed immutable release or commit. From the Akaunting root, place that source in modules/Oidc (do not include vendor or a second core checkout), then add a Composer path package:

```sh
composer config repositories.librecode-oidc '{"type":"path","url":"modules/Oidc","options":{"symlink":false}}'
composer require 'librecodecoop/akaunting-oidc:*@dev' --minimal-changes
php artisan package:discover
php artisan migrate --path=vendor/librecodecoop/akaunting-oidc/Database/Migrations --force
php artisan route:list --path=oidc
```

The development branch is not a released version. Pin the module source to the reviewed commit and review the Composer lock diff and security audit. Do not suppress upstream advisories to force installation. Deploy the resulting manifest and lock together; use the host's normal reproducible Composer install process. Package discovery registers the guest routes without a company-specific module activation. Migrations create only oidc_* tables. Do not run a broad migrate:fresh or modify core data on a real instance.

## Deployment-owned configuration

Add values to the host's secret/config management, not Git. Example values below are synthetic; use the actual instance URL and native account IDs:

```dotenv
AKAUNTING_OIDC_ENABLED=false
AKAUNTING_OIDC_BASE_URL=https://accounting.example.org
AKAUNTING_OIDC_TRUSTED_ORIGINS=https://idp.example.org
AKAUNTING_OIDC_ADMIN_IDS=1
AKAUNTING_OIDC_RECOVERY_IDS=1
AKAUNTING_OIDC_ALLOW_JIT=false
AKAUNTING_OIDC_PROVISIONER_IDS=
AKAUNTING_OIDC_PROVISION_ROLE_IDS=
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
```

Origins are exact HTTPS scheme/host/port values, with no paths, wildcards, credentials, fragments or IP literals. Add any additional origins used by discovery, token, authorization, JWKS, UserInfo or logout endpoints only after reviewing those endpoints. Restrict network egress to the approved IdP infrastructure and use trusted DNS and TLS. Do not use an insecure TLS workaround. Configure trusted reverse proxies correctly; the browser-facing request must match the canonical HTTPS origin. Run the host's normal config/cache refresh procedure after changes.

Administrators listed here must also have native read-admin-panel, read-auth-users and update-auth-users permissions and an enabled company. This allowlist grants explicit **instance-wide identity administration**, not merely administration of one company. Each change requires the local administrator's password and CSRF protection. Keep the list minimal.

## Configure the provider

Log in with the local administrator at the regular Akaunting login page and open /oidc/admin (also linked from the native profile menu). Configure a confidential client in your OIDC IdP. For a slug of nextcloud, the exact URLs shown in the administration panel are:

- Redirect URI: https://accounting.example.org/oidc/callback/nextcloud
- Back-channel logout URI: https://accounting.example.org/oidc/backchannel/nextcloud
- Post-logout redirect: https://accounting.example.org/oidc/logged-out

Choose Authorization Code, PKCE S256, client_secret_basic or client_secret_post, and a supported asymmetric signing algorithm. Use openid profile email; add groups only if the provider publishes that claim. Do not request offline_access. Set the issuer exactly as advertised by discovery, including its path. If discovery uses a nonstandard URL, enter it explicitly. Set optional group claim/name filter, ACR, max_age and session lifetime. Enable each logout capability only if supported and configured at the IdP. Set the button text, e.g. "Continuar com Nextcloud". Use the metadata/key diagnostic, then save.

For Nextcloud, verify the OIDC Identity Provider app's actual issuer and discovery URL (including index.php when present), registered callback and scopes. For Authentik, verify the provider issuer mode and discovery metadata. Neither is hardcoded; Keycloak and other conforming confidential OIDC issuers use the same configuration. Provider-specific compatibility is subject to staging tests.

## Map an existing account

Find the user's immutable sub at the IdP and native numeric Akaunting user ID independently. Bind both in the admin panel. Do not infer sub from email, display name or username. The module uses issuer + sub, not email, for identity. The native account must be enabled and have at least one enabled company. Roles, company membership and financial history are untouched.

Activate AKAUNTING_OIDC_ENABLED only after configuring the provider and validating recovery. In a separate browser session test local recovery, OIDC login, allowed company, denied company, disabled identity, expiry, local and federated logout, API/MCP access and reverse proxy logs. Enable OIDC-only for a normal user only after validating their identity. Admin/recovery IDs always retain native login.

## Optional JIT provisioning

Leave disabled initially. Explicitly set ALLOW_JIT, provisioner and role allowlists in deployment configuration; then enable automatic provisioning per provider and enter mappings such as:

```json
[{"group":"Accounting","company_ids":[2],"role_id":4}]
```

The role and company IDs are local Akaunting IDs, not IdP-supplied identifiers. A single exact group rule must match. The fixed provisioning user must have create-auth-users and read-auth-roles, and belong to every enabled target company. Only approved non-privileged roles are allowed. A verified email is required for creation; an existing email (even disabled/deleted) causes denial, not linking. Existing users' roles/memberships are never synchronized or overwritten. The native CreateUser job retains its own plan limits, hooks, and invitation behaviour. Confirm these and mail delivery in staging. The module does not bypass licensing restrictions. Standalone JIT tests use a native-job test double; the separate upstream integration test exercises the actual native CreateUser job with an in-memory database and captured notifications. Qualify the real deployment, plan limits and mail before enabling.

## Operate and recover

- Disabling a provider or changing its configuration revokes its sessions. Disabling a link revokes that identity's sessions; OIDC-only remains until explicitly cleared. Remove a user from the native account/company or revoke sessions to offboard immediately on the next request.
- A user's IdP group change is enforced at their next authentication. Without a valid Back-Channel Logout event or local revocation, an already-established session can last until its configured expiry.
- Native logout ends the local session. Use the explicit federated logout action for optional IdP end-session and access-token revocation. Remote failure does not keep the local session alive. API tokens are not revoked by OIDC logout.
- Run the host scheduler (schedule:run) so oidc:prune executes daily, or run php artisan oidc:prune explicitly. Expired session credentials are erased; audit/session history is retained 90 days by default.
- Protect and redact callback query strings, logout redirects and admin request bodies in web/proxy/APM logs. OIDC authorization codes, passwords, secrets and tokens must not be recorded. Do not enable APP_DEBUG in production.

Rollback: set AKAUNTING_OIDC_ENABLED=false and refresh cached config. Existing OIDC sessions become invalid; native password authentication resumes, including previously OIDC-only accounts. Do this only during authorized recovery, with independent native user/role controls in place. Preserve bindings/audit and module tables; no destructive down migration is necessary. For removal, first disable the feature, confirm native recovery and revoke sessions, then remove the Composer package under the normal deployment change process. Keep the migration data/backups for investigation or reinstatement.
