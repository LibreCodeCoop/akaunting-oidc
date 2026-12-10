<?php
declare(strict_types=1);

namespace Modules\Oidc\Tests;

use Illuminate\Support\Facades\Auth;
use Modules\Oidc\Domain\Authentication;
use Modules\Oidc\Models\Identity;
use Modules\Oidc\Models\OidcSession;
use Modules\Oidc\Support\Denied;
use Modules\Oidc\Tests\Fixtures\NativeCreateUser;
use Modules\Oidc\Tests\Fixtures\Role;
use Modules\Oidc\Tests\Fixtures\User;

final class ProvisioningTest extends TestCase
{
    private function provisioner(): array
    {
        if (!class_exists(\App\Jobs\Auth\CreateUser::class,false)) {
            class_alias(NativeCreateUser::class,\App\Jobs\Auth\CreateUser::class);
        }
        NativeCreateUser::$fail=false;
        $actor=$this->user(['is_admin'=>true]);
        $role=Role::create(['name'=>'accountant']);
        config(['oidc.allow_jit'=>true,'oidc.provisioner_ids'=>[$actor->id],'oidc.provision_role_ids'=>[$role->id]]);
        $provider=$this->provider([
            'auto_provision'=>true,'provisioner_id'=>$actor->id,
            'group_mapping'=>[['group'=>'Accounting','company_ids'=>[1],'role_id'=>$role->id]],
        ]);
        return [$provider,$actor,$role];
    }

    public function testProvisioningUsesNativeJobAdapterAndNeverImpersonatesActor(): void
    {
        [$provider,$actor,$role]=$this->provisioner();
        [$user,$session,$landing]=app(Authentication::class)->resolve($provider,$this->claims());
        self::assertNotSame($actor->id,$user->id);
        self::assertSame([1],$user->companies()->pluck('companies.id')->all());
        self::assertSame([$role->id],$user->roles()->pluck('roles.id')->all());
        self::assertSame('/1/dashboard',$landing);
        self::assertSame($user->id,$session->user_id);
        self::assertTrue(Identity::firstOrFail()->oidc_only);
        self::assertFalse(Auth::guard('web')->check());
        self::assertSame(2,User::count());
    }

    public function testFailedNativeCreationRollsBackAndClearsActor(): void
    {
        [$provider]=$this->provisioner();
        NativeCreateUser::$fail=true;
        try {
            app(Authentication::class)->resolve($provider,$this->claims());
            self::fail('Expected native job failure');
        } catch (\RuntimeException $e) {
            self::assertSame('Native authorization denied',$e->getMessage());
        } finally {
            NativeCreateUser::$fail=false;
        }
        self::assertFalse(Auth::guard('web')->check());
        self::assertSame(1,User::count());
        self::assertSame(0,Identity::count());
        self::assertSame(0,OidcSession::count());
        self::assertSame(0,\Illuminate\Support\Facades\DB::table('oidc_provisioned_emails')->count());
    }

    public function testJitNeverLinksAnExistingEmail(): void
    {
        [$provider]=$this->provisioner();
        $this->user(['email'=>'test-user@example.test']);
        $this->expectExceptionMessage('email_collision');
        app(Authentication::class)->resolve($provider,$this->claims());
    }
}
