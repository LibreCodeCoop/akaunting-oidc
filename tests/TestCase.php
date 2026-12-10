<?php
declare(strict_types=1);

namespace Modules\Oidc\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Modules\Oidc\Models\Identity;
use Modules\Oidc\Models\Provider;
use Modules\Oidc\Providers\Guest;
use Modules\Oidc\Tests\Fixtures\Company;
use Modules\Oidc\Tests\Fixtures\IdentityProvider;
use Modules\Oidc\Tests\Fixtures\Role;
use Modules\Oidc\Tests\Fixtures\User;
use Orchestra\Testbench\TestCase as Base;

abstract class TestCase extends Base
{
    protected function getPackageProviders($app): array
    {
        return [Guest::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'app.key'=>'base64:'.base64_encode(str_repeat('x',32)),
            'app.url'=>'https://rp.example.test',
            'app.env'=>'testing',
            'app.debug'=>false,
            'database.default'=>'testing',
            'database.connections.testing'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'test_','foreign_key_constraints'=>true],
            'session.driver'=>'array',
            'session.secure'=>true,
            'auth.defaults.guard'=>'web',
            'auth.guards.web'=>['driver'=>'session','provider'=>'users'],
            'auth.providers.users'=>['driver'=>'eloquent','model'=>User::class],
            'laratrust.models.role'=>Role::class,
            'oidc.enabled'=>true,
            'oidc.base_url'=>'https://rp.example.test',
            'oidc.trusted_origins'=>[IdentityProvider::ISSUER,'https://other.example.test'],
            'oidc.admin_ids'=>[],
            'oidc.recovery_ids'=>[],
            'oidc.allow_jit'=>false,
            'hashing.bcrypt.rounds'=>4,
        ]);
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('web')->get('auth/login', fn () => response('Native login'))->name('login');
        Route::middleware('web')->post('auth/login', function () {
            $ok = Auth::guard('web')->attempt(request()->only('email','password'));
            return response()->json(['success'=>$ok], $ok ? 200 : 401);
        });
        Route::middleware(['web','auth'])->get('{company_id}/dashboard', function ($companyId) {
            abort_unless(Auth::user()->companies()->where('companies.id', $companyId)->enabled()->exists(),403);
            return response()->json(['user'=>Auth::id(),'company'=>(int)$companyId]);
        })->name('dashboard');
        Route::middleware(['web','auth'])->get('{company_id}/portal', fn () => response('Portal'))->name('portal.dashboard');
        Route::get('api/probe', fn () => response('Independent API'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $t): void {
            $t->id(); $t->string('name'); $t->string('email')->unique(); $t->string('password');
            $t->boolean('enabled')->default(true); $t->boolean('is_admin')->default(false);
            $t->boolean('is_customer')->default(false); $t->string('landing_page')->default('dashboard');
            $t->rememberToken(); $t->timestamps();
        });
        Schema::create('companies', function (Blueprint $t): void {$t->id();$t->boolean('enabled')->default(true);});
        Schema::create('user_companies', function (Blueprint $t): void {$t->unsignedBigInteger('user_id');$t->unsignedBigInteger('company_id');$t->unique(['user_id','company_id']);});
        Schema::create('roles', function (Blueprint $t): void {$t->id();$t->string('name');});
        Schema::create('permissions', function (Blueprint $t): void {$t->id();$t->string('name');});
        Schema::create('role_permissions', function (Blueprint $t): void {$t->unsignedBigInteger('role_id');$t->unsignedBigInteger('permission_id');});
        Schema::create('user_roles', function (Blueprint $t): void {$t->unsignedBigInteger('user_id');$t->unsignedBigInteger('role_id');});
        $this->artisan('migrate', ['--force'=>true])->assertExitCode(0);
        Company::create(['id'=>1,'enabled'=>true]);
        Company::create(['id'=>2,'enabled'=>true]);
    }

    protected function provider(array $overrides = []): Provider
    {
        return Provider::create(array_replace([
            'slug'=>'idp', 'label'=>'Test IdP', 'icon'=>'key',
            'issuer'=>IdentityProvider::ISSUER, 'discovery_url'=>IdentityProvider::ISSUER.'/.well-known/openid-configuration',
            'client_id'=>IdentityProvider::CLIENT,'client_secret'=>IdentityProvider::SECRET,
            'auth_method'=>'client_secret_basic','signing_alg'=>'RS256','scopes'=>'openid profile email groups',
            'endpoint_origins'=>[],'group_claim'=>'groups','required_groups'=>['Accounting'],
            'group_mapping'=>[],'session_seconds'=>3600,'enabled'=>true,
            'rp_logout'=>true,'backchannel_logout'=>true,'revoke_tokens'=>true,'auto_provision'=>false,
        ],$overrides))->refresh();
    }

    protected function user(array $overrides = [], array $companies = [1]): User
    {
        $user = User::create(array_replace([
            'name'=>'Native User','email'=>'native-'.bin2hex(random_bytes(5)).'@example.test',
            'password'=>Hash::make('native-password'),'enabled'=>true,'landing_page'=>'dashboard',
        ],$overrides));
        $user->companies()->attach($companies);
        return $user;
    }

    protected function bind(Provider $provider, User $user, string $subject = IdentityProvider::SUBJECT, bool $only = false): Identity
    {
        return Identity::create([
            'provider_id'=>$provider->id,'user_id'=>$user->id,'subject'=>$subject,
            'identity_hash'=>Identity::key($provider->issuer,$subject),'oidc_only'=>$only,'enabled'=>true,
        ])->refresh();
    }

    protected function claims(array $overrides = []): array
    {
        return array_replace([
            'subject'=>IdentityProvider::SUBJECT,'sid'=>'test-sid','groups'=>['Accounting'],
            'email'=>'test-user@example.test','email_verified'=>true,'name'=>'Test User',
            'id_token'=>null,'access_token'=>null,
        ],$overrides);
    }
}
