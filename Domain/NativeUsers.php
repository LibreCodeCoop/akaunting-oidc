<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Domain;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Oidc\Models\Provider;
use Modules\Oidc\Support\Denied;

/** The only adapter to Akaunting's native accounts, permissions and jobs. */
class NativeUsers
{
    public function find(int $id): ?Authenticatable
    {
        $model = config('auth.providers.users.model');
        return $model::query()->find($id);
    }

    public function eligible(?Authenticatable $user): bool
    {
        return $user !== null && (bool) $user->enabled
            && $user->withoutEvents(fn () => $user->companies()->enabled()->exists());
    }

    public function landing(Authenticatable $user): string
    {
        $company = $user->withoutEvents(fn () => $user->companies()->enabled()->orderBy('companies.id')->first());
        if (!$company) {
            throw new Denied('no_company');
        }
        if ($user->isCustomer()) {
            return route('portal.dashboard', ['company_id' => $company->id], false);
        }
        $route = $user->landing_page;
        if (!is_string($route) || !\Illuminate\Support\Facades\Route::has($route)) {
            $route = 'dashboard';
        }
        return route($route, ['company_id' => $company->id], false);
    }

    public function isAdministrator(?Authenticatable $user): bool
    {
        return $user !== null && in_array((int) $user->getAuthIdentifier(), (array) config('oidc.admin_ids'), true)
            && $this->eligible($user)
            && $user->can('read-admin-panel') && $user->can('read-auth-users') && $user->can('update-auth-users');
    }

    /**
     * Opt-in just-in-time provisioning delegates to the native job, including
     * the plan check, native events, roles, company membership and invitation.
     * The operator explicitly authorizes a fixed provisioner and role IDs.
     * Never set the provisioner as a session identity or impersonate via login.
     */
    public function provision(Provider $provider, array $claims): Authenticatable
    {
        if (!config('oidc.allow_jit') || !$provider->auto_provision || !$provider->provisioner_id
            || !in_array($provider->provisioner_id, (array) config('oidc.provisioner_ids'), true)
            || !$claims['email_verified'] || !is_string($claims['email'])
            || strlen($claims['email']) > 255 || !filter_var($claims['email'], FILTER_VALIDATE_EMAIL)) {
            throw new Denied('not_linked');
        }

        $matches = array_values(array_filter($provider->group_mapping ?? [], fn ($rule) => in_array($rule['group'], $claims['groups'], true)));
        if (count($matches) !== 1) {
            throw new Denied('ambiguous_provision_mapping');
        }
        $rule = $matches[0];
        $roleId = (int) $rule['role_id'];
        $companies = $rule['company_ids'];
        if (!$companies || !in_array($roleId, (array) config('oidc.provision_role_ids'), true)) {
            throw new Denied('provision_mapping_denied');
        }
        $actor = $this->find($provider->provisioner_id);
        if (!$this->eligible($actor) || !$actor->can('create-auth-users') || !$actor->can('read-auth-roles')) {
            throw new Denied('provisioner_denied');
        }
        $allowed = $actor->withoutEvents(fn () => $actor->companies()->enabled()->pluck('companies.id')->map(fn ($id) => (int) $id)->all());
        if (array_diff($companies, $allowed)) {
            throw new Denied('company_denied');
        }
        $roleModel = config('laratrust.models.role');
        $role = $roleModel::query()->find($roleId);
        if (!$role || in_array(strtolower($role->name), ['admin', 'administrator', 'super-admin', 'owner'], true)) {
            throw new Denied('role_denied');
        }
        $privileged = ['create-auth-users', 'update-auth-users', 'delete-auth-users', 'create-auth-roles',
            'update-auth-roles', 'delete-auth-roles', 'create-roles-roles', 'update-roles-roles', 'delete-roles-roles'];
        if ($role->permissions()->whereIn('name', $privileged)->exists()) {
            throw new Denied('role_denied');
        }
        $email = strtolower($claims['email']);
        $model = config('auth.providers.users.model');
        if ($model::withoutGlobalScopes()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            // An existing account, even a disabled/deleted account, must be
            // explicitly bound by an administrator. E-mail is never identity.
            throw new Denied('email_collision');
        }
        // Globally unique reservation serializes concurrent JIT attempts across
        // issuers. This does not alter Akaunting's native users table.
        DB::table('oidc_provisioned_emails')->insert(['email_hash' => hash('sha256', $email), 'created_at' => now()]);
        $guard = Auth::guard('web');
        if ($guard->check()) {
            throw new Denied('already_authenticated');
        }
        $name = is_string($claims['name']) ? trim($claims['name']) : '';
        $name = preg_replace('/[\x00-\x1f\x7f]/u', '', $name) ?? '';
        if ($name === '') {
            $name = strstr($email, '@', true);
        }

        // setUser is request-local; unlike login/onceUsingId it does not write
        // a session or recaller cookie. Clear the actor even on native failures.
        try {
            $guard->setUser($actor);
            $created = (new \App\Jobs\Auth\CreateUser([
                'name' => Str::limit($name, 255, ''), 'email' => $email, 'password' => Str::random(64),
                'enabled' => true, 'locale' => config('app.locale', 'en-GB'), 'landing_page' => 'dashboard',
                'roles' => [$roleId], 'companies' => $companies,
                'created_from' => 'oidc::jit', 'created_by' => $provider->provisioner_id,
            ]))->handle();
        } finally {
            $guard->forgetUser();
        }
        if (!$this->eligible($created)) {
            throw new Denied('provision_failed');
        }
        $actualCompanies = $created->withoutEvents(fn () => $created->companies()->enabled()->pluck('companies.id')->map(fn ($id) => (int) $id)->all());
        $actualRoles = $created->roles()->pluck('roles.id')->map(fn ($id) => (int) $id)->all();
        if (array_diff($actualCompanies, $companies) || array_diff($companies, $actualCompanies)
            || $actualRoles !== [$roleId]
            || $model::withoutGlobalScopes()->whereRaw('LOWER(email) = ?', [$email])->count() !== 1) {
            throw new Denied('provision_failed');
        }
        return $created;
    }
}
