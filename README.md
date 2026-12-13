# Akaunting OIDC

Independent OpenID Connect authentication module for Akaunting, maintained by LibreCode Coop.

**Development preview (0.1.0).** No production deployment, marketplace release or OIDC certification is implied. Read the [installation and operations guide](docs/installation.md) and [Portuguese guide](docs/pt-BR.md) before enabling. See [security model and limitations](docs/security.md).

## Features

- Multiple confidential OIDC clients with discovery, per-provider login labels, icons and group filters.
- Authorization Code Flow with PKCE S256, one-time browser-bound state and nonce, signed ID token verification and subject-bound UserInfo. MFA is enforced by the IdP; optional ACR and authentication age requirements are checked locally.
- Explicit issuer/subject bindings to existing native Akaunting user IDs; no account takeover by matching an email address.
- Opt-in just-in-time provisioning through the native user creation job, approved group/company/role mappings and verified email. Disabled by default; do not enable before validating your own native provisioning workflow.
- Native web sessions, expiry, administrator revocation, signed Back-Channel Logout, optional RP-Initiated Logout and access-token revocation.
- Instance administrator configuration, metadata/signing-key diagnostics, encrypted credentials, audit events and daily pruning.
- Native password login remains available for recovery and administrators. API authentication is unchanged.
- English and Brazilian Portuguese.

The module is discovered by Laravel Composer package discovery before authentication. No core patch, replacement login page, custom OAuth proxy or change to Akaunting user/financial tables is needed.

## Compatibility and verification

PHP 8.3+, Laravel 10–12 declared by the package. Standalone tests exercise Laravel 12 with an in-memory database and a synthetic IdP signing real RSA JWTs. The upstream Akaunting 3.3.3 / Laravel 10 integration suite uses real core models, migrations, routes, session guard and CreateUser job with synthetic accounts and IdP, capturing notifications in memory. The actual organization's IdP and its deployment topology still require staging validation. Laravel 11 and other database engines and provider implementations are not independently qualified.

```sh
composer install
composer audit --locked
composer test
```

Use `sh tests/run-native-integration.sh` for a clean, Docker-isolated upstream integration run. This downloads the pinned source and installs its existing dependencies without suppressing advisories; tests run without external network access. The default run tests 3.3.3. Run `sh tests/run-native-integration.sh 3.3.1` to qualify the deployed-source upgrade to 3.3.3, including Composer manifest restoration, production autoload/cache regeneration, native update:finish and migrations on isolated MySQL 9.5.0. It verifies disabled OIDC records, encrypted configuration, route discovery and multi-company item category migration without changing item values; this is not a full production upgrade of all installed modules or financial data. The upstream versions have inherited dependency advisories and must be assessed independently. The module's standalone lock is separate from the host application's lock.

## License

AGPL-3.0-or-later. Akaunting is a separate project with its own license. This is an independent extension, not an official Akaunting product.
