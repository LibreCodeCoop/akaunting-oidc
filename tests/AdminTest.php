<?php
declare(strict_types=1);

namespace Modules\Oidc\Tests;

use Illuminate\Support\Facades\DB;
use Modules\Oidc\Models\Provider;
use Modules\Oidc\Tests\Fixtures\IdentityProvider;

final class AdminTest extends TestCase
{
    private function form(array $overrides=[]): array
    {
        return array_replace([
            'slug'=>'idp','label'=>'Example IDP','icon'=>'key',
            'issuer'=>IdentityProvider::ISSUER,'client_id'=>IdentityProvider::CLIENT,'client_secret'=>IdentityProvider::SECRET,
            'auth_method'=>'client_secret_basic','signing_alg'=>'RS256','scopes'=>'openid profile email',
            'group_claim'=>'groups','session_seconds'=>'3600','current_password'=>'native-password',
        ],$overrides);
    }

    public function testAdminMustBeAllowlistedAndReauthenticate(): void
    {
        $this->get('https://rp.example.test/oidc/admin')->assertForbidden();
        $admin=$this->user(['is_admin'=>true]);
        $this->actingAs($admin,'web')->get('https://rp.example.test/oidc/admin')->assertForbidden();
        config(['oidc.admin_ids'=>[$admin->id]]);
        $this->get('https://rp.example.test/oidc/admin')->assertOk()->assertSee('OpenID Connect settings');
        $this->post('https://rp.example.test/oidc/admin',$this->form(['current_password'=>'wrong']))->assertForbidden();
        self::assertSame(0,Provider::count());
        $this->post('https://rp.example.test/oidc/admin',$this->form())->assertRedirect();
        $p=Provider::firstOrFail();
        self::assertSame(IdentityProvider::SECRET,$p->client_secret);
        self::assertNotSame(IdentityProvider::SECRET,DB::table('oidc_providers')->value('client_secret'));
        $this->get('https://rp.example.test/oidc/admin/idp')->assertOk()->assertDontSee(IdentityProvider::SECRET);
    }

    public function testRecoveryCannotBeOidcOnlyAndProviderIdentityIsImmutable(): void
    {
        $p=$this->provider(['enabled'=>false]);
        $admin=$this->user(['is_admin'=>true]);
        config(['oidc.admin_ids'=>[$admin->id],'oidc.recovery_ids'=>[$admin->id]]);
        $this->actingAs($admin,'web');
        $this->post('https://rp.example.test/oidc/admin/idp/identities',[
            'subject'=>'admin-sub','user_id'=>$admin->id,'oidc_only'=>'1','current_password'=>'native-password',
        ])->assertRedirect()->assertSessionHas('oidc_error');
        self::assertSame(0,$p->identities()->count());
        $this->post('https://rp.example.test/oidc/admin/idp',$this->form(['issuer'=>'https://other.example.test','client_secret'=>'']))
            ->assertRedirect()->assertSessionHas('oidc_error');
        self::assertSame(IdentityProvider::ISSUER,$p->fresh()->issuer);
    }
}
