<?php
declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\Auth\User;
use Modules\Oidc\Domain\Protocol;
use Modules\Oidc\Models\Provider;
use Modules\Oidc\Models\Identity;
use Modules\Oidc\Models\OidcSession;
use Modules\Oidc\Tests\Fixtures\IdentityProvider;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\CreatesApplication;

require_once dirname(__DIR__, 3) . '/modules/Oidc/tests/Fixtures/IdentityProvider.php';

/** Run inside a disposable upstream Akaunting checkout; never on production. */
final class OidcModuleIntegrationTest extends TestCase
{
    use CreatesApplication, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url'=>'https://rp.example.test',
            'oidc.enabled'=>true,'oidc.base_url'=>'https://rp.example.test',
            'oidc.trusted_origins'=>[IdentityProvider::ISSUER],
            'oidc.admin_ids'=>[],'oidc.recovery_ids'=>[],
            'oidc.allow_jit'=>false,
        ]);
        DB::table('companies')->insert(['id'=>1,'domain'=>'example.test','enabled'=>1,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('users')->insert(['id'=>1,'name'=>'Test User','email'=>'test@company.com','password'=>bcrypt('synthetic-password'),'enabled'=>1,'landing_page'=>'dashboard','locale'=>'en-GB','created_at'=>now(),'updated_at'=>now()]);
        DB::table('user_companies')->insert(['user_id'=>1,'company_id'=>1]);
        $this->app['auth']->forgetGuards();
    }

    public static function revocationMethods(): array
    {
        return ['signed back-channel logout'=>[false], 'operator disablement'=>[true]];
    }

    #[DataProvider('revocationMethods')]
    public function testExplicitIdentityEntersRealAkauntingSessionAndRevocationBlocksIt(bool $operator): void
    {
        $user=User::where('email','test@company.com')->firstOrFail();
        $company=$user->companies()->enabled()->firstOrFail();
        $userCount=User::count();
        $provider=Provider::create([
            'slug'=>'idp','label'=>'Synthetic IdP','icon'=>'key',
            'issuer'=>IdentityProvider::ISSUER,'discovery_url'=>IdentityProvider::ISSUER.'/.well-known/openid-configuration',
            'client_id'=>IdentityProvider::CLIENT,'client_secret'=>IdentityProvider::SECRET,
            'auth_method'=>'client_secret_basic','signing_alg'=>'RS256','scopes'=>'openid profile email groups',
            'endpoint_origins'=>[],'group_claim'=>'groups','required_groups'=>['Accounting'],'group_mapping'=>[],
            'session_seconds'=>3600,'enabled'=>true,'rp_logout'=>true,'backchannel_logout'=>true,'revoke_tokens'=>true,'auto_provision'=>false,
        ])->refresh();
        Identity::create(['provider_id'=>$provider->id,'user_id'=>$user->id,'subject'=>IdentityProvider::SUBJECT,
            'identity_hash'=>Identity::key($provider->issuer,IdentityProvider::SUBJECT),'oidc_only'=>true,'enabled'=>true]);
        $idp=new IdentityProvider();
        $this->app->instance(Protocol::class,new Protocol($idp));
        $start=$this->get('https://rp.example.test/oidc/login/idp');
        $start->assertStatus(302);
        $params=$idp->acceptAuthorization($start->headers->get('Location'));
        self::assertNotEmpty($params['state']);
        $this->withUnencryptedCookie(config('session.cookie'),$start->getCookie(config('session.cookie'),false)->getValue());
        $this->app['auth']->forgetGuards();
        $response=$this->get('https://rp.example.test/oidc/callback/idp?'.http_build_query([
            'state'=>$params['state'],'code'=>'authorization-code','iss'=>IdentityProvider::ISSUER,
        ]));
        $response->assertRedirect(route('dashboard',['company_id'=>$company->id]));
        $this->assertAuthenticatedAs($user,'web');
        self::assertSame($userCount,User::count());
        self::assertSame((int)$user->id,OidcSession::firstOrFail()->user_id);
        $this->withUnencryptedCookie(config('session.cookie'),$response->getCookie(config('session.cookie'),false)->getValue());
        $session=OidcSession::firstOrFail();
        self::assertNotNull($session->id_token);
        self::assertNotNull($session->access_token);
        if ($operator) {
            $this->artisan('oidc:disable',[
                'provider'=>'idp','subject'=>IdentityProvider::SUBJECT,'user-id'=>$user->id,
            ])->assertExitCode(0);
            self::assertFalse(Identity::firstOrFail()->enabled);
        } else {
            $this->post('https://rp.example.test/oidc/backchannel/idp',['logout_token'=>$idp->logoutJwt()])->assertOk();
        }
        $session->refresh();
        self::assertNotNull($session->revoked_at);
        self::assertNull($session->id_token);
        self::assertNull($session->access_token);
        self::assertSame($userCount,User::count());
        self::assertTrue((bool)$user->fresh()->enabled);
        $this->app['auth']->forgetGuards();
        $this->get(route('dashboard',['company_id'=>$company->id]))->assertRedirect(route('login'));
        $this->assertGuest('web');
    }
    public static function onboardingProfiles(): array
    {
        return [
            'approved'=>[[], true],
            'unverified email'=>[['email_verified'=>false], false],
            'existing local email'=>[['email'=>'test@company.com'], false],
            'outside authorized group'=>[['groups'=>['Other']], false],
        ];
    }

    #[DataProvider('onboardingProfiles')]
    public function testNativeProvisioningThroughFirstLogin(array $profile, bool $allowed): void
    {
        $actor=User::findOrFail(1);
        $admin=\App\Models\Auth\Role::create(['name'=>'oidc-provisioner','display_name'=>'Test provisioner']);
        $role=\App\Models\Auth\Role::create(['name'=>'oidc-accountant','display_name'=>'Test accountant']);
        foreach (['create-auth-users','read-auth-roles'] as $name) {
            $permission=\App\Models\Auth\Permission::create(['name'=>$name,'display_name'=>$name]);
            $admin->permissions()->attach($permission->id);
        }
        $actor->attachRole($admin);
        self::assertTrue($actor->can('create-auth-users'));
        self::assertTrue($actor->can('read-auth-roles'));
        config(['oidc.allow_jit'=>true,'oidc.provisioner_ids'=>[$actor->id],'oidc.provision_role_ids'=>[$role->id]]);
        $provider=Provider::create([
            'slug'=>'jit','label'=>'Synthetic IdP','icon'=>'key',
            'issuer'=>IdentityProvider::ISSUER,'discovery_url'=>IdentityProvider::ISSUER.'/.well-known/openid-configuration',
            'client_id'=>IdentityProvider::CLIENT,'client_secret'=>IdentityProvider::SECRET,
            'auth_method'=>'client_secret_basic','signing_alg'=>'RS256','scopes'=>'openid profile email groups',
            'endpoint_origins'=>[],'group_claim'=>'groups','required_groups'=>['Accounting'],
            'group_mapping'=>[['group'=>'Accounting','company_ids'=>[1],'role_id'=>$role->id]],
            'session_seconds'=>3600,'enabled'=>true,'auto_provision'=>true,'provisioner_id'=>$actor->id,
        ])->refresh();
        // Exercise the HTTP callback, verified UserInfo and real native job.
        \Illuminate\Support\Facades\Notification::fake();
        $idp=new IdentityProvider();
        $idp->profileOverrides=array_replace(['email'=>'jit@example.test'], $profile);
        $this->app->instance(Protocol::class,new Protocol($idp));
        $start=$this->get('https://rp.example.test/oidc/login/jit');
        $start->assertStatus(302);
        $params=$idp->acceptAuthorization($start->headers->get('Location'));
        $this->withUnencryptedCookie(config('session.cookie'),$start->getCookie(config('session.cookie'),false)->getValue());
        $this->app['auth']->forgetGuards();
        $response=$this->get('https://rp.example.test/oidc/callback/jit?'.http_build_query([
            'state'=>$params['state'],'code'=>'authorization-code','iss'=>IdentityProvider::ISSUER,
        ]));
        if (!$allowed) {
            $response->assertRedirect(route('login'));
            $this->assertGuest('web');
            self::assertSame(1,User::count());
            self::assertSame(0,Identity::count());
            self::assertSame(0,OidcSession::count());
            self::assertSame(0,DB::table('oidc_provisioned_emails')->count());
            return;
        }
        $user=User::where('email','jit@example.test')->firstOrFail();
        $response->assertRedirect(route('dashboard',['company_id'=>1]));
        $this->assertAuthenticatedAs($user,'web');
        self::assertNotSame((int)$actor->id,(int)$user->id);
        self::assertSame([1],$user->companies()->pluck('companies.id')->map(fn ($id)=>(int)$id)->all());
        self::assertSame([(int)$role->id],$user->roles()->pluck('roles.id')->map(fn ($id)=>(int)$id)->all());
        self::assertSame(2,User::count());
        self::assertSame((int)$user->id,OidcSession::firstOrFail()->user_id);
        $identity=Identity::firstOrFail();
        self::assertTrue($identity->oidc_only);
        self::assertSame(IdentityProvider::SUBJECT,$identity->subject);
        self::assertSame((int)$user->id,$identity->user_id);
        // A second verified resolution reuses the binding instead of creating
        // another user, even when a profile's email changes.
        [$same]=app(\Modules\Oidc\Domain\Authentication::class)->resolve($provider,[
            'subject'=>IdentityProvider::SUBJECT,'sid'=>'repeat-jit','groups'=>['Accounting'],
            'email'=>'changed@example.test','email_verified'=>true,'name'=>'Changed profile',
            'id_token'=>null,'access_token'=>null,
        ]);
        self::assertSame((int)$user->id,(int)$same->id);
        self::assertSame(2,User::count());
        self::assertSame(1,Identity::count());
        self::assertSame('jit@example.test',$user->fresh()->email);
    }
}
