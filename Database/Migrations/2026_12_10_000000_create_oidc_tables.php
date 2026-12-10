<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('oidc_providers', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('label', 120);
            $table->string('button_text', 120)->nullable();
            $table->string('icon', 20)->default('key');
            $table->text('issuer');
            $table->text('discovery_url');
            $table->string('client_id', 255);
            $table->char('registration_hash', 64)->unique();
            $table->text('client_secret');
            $table->string('auth_method', 32)->default('client_secret_basic');
            $table->string('signing_alg', 12)->default('RS256');
            $table->string('scopes', 500)->default('openid profile email');
            $table->text('endpoint_origins');
            $table->string('group_claim', 100)->default('groups');
            $table->text('required_groups');
            $table->string('required_acr', 255)->nullable();
            $table->unsignedInteger('max_age')->nullable();
            $table->unsignedInteger('session_seconds')->default(14400);
            $table->boolean('enabled')->default(false);
            $table->boolean('rp_logout')->default(false);
            $table->boolean('backchannel_logout')->default(false);
            $table->boolean('revoke_tokens')->default(false);
            $table->boolean('auto_provision')->default(false);
            $table->unsignedBigInteger('provisioner_id')->nullable();
            $table->text('group_mapping');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });
        Schema::create('oidc_identities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('provider_id')->constrained('oidc_providers')->restrictOnDelete();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('subject', 255);
            $table->char('identity_hash', 64)->unique();
            $table->boolean('enabled')->default(true);
            $table->boolean('oidc_only')->default(false);
            $table->unique(['provider_id', 'user_id']);
            $table->timestamps();
        });
        Schema::create('oidc_attempts', function (Blueprint $table): void {
            $table->char('state_hash', 64)->primary();
            $table->char('session_hash', 64)->unique();
            $table->foreignId('provider_id')->constrained('oidc_providers')->cascadeOnDelete();
            $table->unsignedInteger('provider_revision');
            $table->text('parameters');
            $table->timestamp('expires_at')->index();
        });
        Schema::create('oidc_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('identity_id')->constrained('oidc_identities')->restrictOnDelete();
            $table->foreignId('provider_id')->constrained('oidc_providers')->restrictOnDelete();
            $table->unsignedBigInteger('user_id')->index();
            $table->char('subject_hash', 64);
            $table->char('sid_hash', 64)->nullable();
            $table->unsignedInteger('provider_revision');
            $table->timestamp('expires_at')->index();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->text('id_token')->nullable();
            $table->text('access_token')->nullable();
            $table->index(['provider_id', 'subject_hash']);
            $table->index(['provider_id', 'sid_hash']);
            $table->timestamps();
        });
        Schema::create('oidc_logout_replays', function (Blueprint $table): void {
            $table->char('event_hash', 64)->primary();
            $table->timestamp('expires_at')->index();
        });
        Schema::create('oidc_provisioned_emails', function (Blueprint $table): void {
            $table->char('email_hash', 64)->primary();
            $table->timestamp('created_at');
        });
        Schema::create('oidc_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event', 64);
            $table->unsignedBigInteger('provider_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('result', 32);
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        // Explicit migration rollback only. Disabling the feature does not erase data.
        foreach (['oidc_audit_events', 'oidc_provisioned_emails', 'oidc_logout_replays',
            'oidc_sessions', 'oidc_attempts', 'oidc_identities', 'oidc_providers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
