<?php
declare(strict_types=1);

namespace Modules\Oidc\Tests;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Oidc\Domain\Attempts;
use Modules\Oidc\Domain\Authentication;
use Modules\Oidc\Domain\NativeUsers;
use Modules\Oidc\Domain\Sessions;
use Modules\Oidc\Models\Identity;
use Modules\Oidc\Tests\Fixtures\IdentityProvider;
use Modules\Oidc\Support\Denied;

final class IdentitySessionTest extends TestCase
{
    public function testStateIsBoundToBrowserProviderRevisionAndConsumedOnce(): void
    {
        $provider=$this->provider();
        $attempts=app(Attempts::class);
        $params=$attempts->begin($provider,'browser-a');
        $other=$this->provider(['slug'=>'other','client_id'=>'other-client']);
        foreach ([[$provider,'browser-b'],[$other,'browser-a']] as [$p,$browser]) {
            try {
                $attempts->consume($p,$browser,$params['state']);
                self::fail('Cross-browser/provider state accepted');
            } catch (Denied $e) {
                self::assertSame('invalid_state',$e->reason);
            }
        }
        self::assertSame($params,$attempts->consume($provider,'browser-a',$params['state']));
        $this->expectExceptionMessage('invalid_state');
        $attempts->consume($provider,'browser-a',$params['state']);
    }

    public function testNoEmailBasedAssociation(): void
    {
        $provider=$this->provider();
        $this->user(['email'=>'test-user@example.test']);
        $this->expectExceptionMessage('not_linked');
        app(Authentication::class)->resolve($provider,$this->claims());
    }

    public function testExplicitSubjectPreservesLocalAccountAndCompany(): void
    {
        $provider=$this->provider();
        $user=$this->user([], [2]);
        $link=$this->bind($provider,$user);
        [$resolved,$session,$path]=app(Authentication::class)->resolve($provider,$this->claims(['email'=>'different@example.test']));
        self::assertSame($user->id,$resolved->getAuthIdentifier());
        self::assertSame('/2/dashboard',$path);
        self::assertSame($user->email,$resolved->email);
        self::assertSame($link->id,$session->identity_id);
        self::assertTrue(app(Sessions::class)->valid($session->id,$user->id));
        self::assertFalse(app(Sessions::class)->valid($session->id,$user->id+1));
        $user->update(['enabled'=>false]);
        $this->expectExceptionMessage('account_denied');
        app(Authentication::class)->resolve($provider,$this->claims());
    }

    public function testBackchannelRevokesOnlyMatchingSidAndReplayCannotRevokeNewSession(): void
    {
        $provider=$this->provider();
        $user=$this->user(); $link=$this->bind($provider,$user);
        $sessions=app(Sessions::class);
        $a=$sessions->create($provider,$link,$this->claims());
        $b=$sessions->create($provider,$link,$this->claims(['sid'=>'other-sid']));
        $claims=['jti'=>'once','subject'=>IdentityProvider::SUBJECT,'sid'=>'test-sid'];
        self::assertSame(1,$sessions->backchannel($provider,$claims));
        self::assertFalse($sessions->valid($a->id,$user->id));
        self::assertTrue($sessions->valid($b->id,$user->id));
        $c=$sessions->create($provider,$link,$this->claims());
        try {
            $sessions->backchannel($provider,$claims);
            self::fail('Replay accepted');
        } catch (Denied $error) {
            self::assertSame('logout_replay',$error->reason);
        }
        self::assertTrue($sessions->valid($c->id,$user->id));
        $provider->revision++;
        $provider->save();
        self::assertFalse($sessions->valid($b->id,$user->id));
    }

    public function testCliDisablesOnlyAnExactIdentityAndRevokesItsSessions(): void
    {
        $provider=$this->provider();
        $user=$this->user();
        $link=$this->bind($provider,$user,IdentityProvider::SUBJECT,true);
        $other=$this->bind($provider,$this->user(),'other-subject');
        $sessions=app(Sessions::class);
        $a=$sessions->create($provider,$link,$this->claims(['id_token'=>'synthetic-id','access_token'=>'synthetic-access']));
        self::assertSame('synthetic-id',$a->fresh()->id_token);
        self::assertSame('synthetic-access',$a->fresh()->access_token);
        $b=$sessions->create($provider,$other,$this->claims(['subject'=>'other-subject']));
        $args=['provider'=>$provider->slug,'subject'=>IdentityProvider::SUBJECT,'user-id'=>$user->id];
        foreach ([
            ['provider'=>'IDP'],
            ['subject'=>'unknown'],
            ['user-id'=>$other->user_id],
        ] as $wrong) {
            $this->artisan('oidc:disable',array_replace($args,$wrong))->assertExitCode(1);
            self::assertTrue($sessions->valid($a->id,$user->id));
        }
        $this->artisan('oidc:disable',$args)->assertExitCode(0);
        self::assertFalse($link->fresh()->enabled);
        self::assertTrue($link->fresh()->oidc_only);
        self::assertFalse($sessions->valid($a->id,$user->id));
        $revoked=$a->fresh();
        self::assertNotNull($revoked->revoked_at);
        self::assertNull($revoked->id_token);
        self::assertNull($revoked->access_token);
        self::assertTrue($sessions->valid($b->id,$other->user_id));
        self::assertTrue($user->fresh()->enabled);
        $this->artisan('oidc:disable',$args)->assertExitCode(0);
        self::assertSame(1,DB::table('oidc_audit_events')->where('event','identity_disabled_cli')->count());
        $this->expectExceptionMessage('identity_denied');
        app(Authentication::class)->resolve($provider,$this->claims());
    }

    public function testNativeLocalLoginBlockedOnlyForExplicitOidcOnlyIdentity(): void
    {
        $provider=$this->provider();
        $user=$this->user();
        $this->bind($provider,$user,IdentityProvider::SUBJECT,true);
        $this->postJson('https://rp.example.test/auth/login',['email'=>$user->email,'password'=>'native-password'])->assertUnauthorized();
        $this->assertGuest('web');
        $this->get('https://rp.example.test/api/probe')->assertOk();
        config(['oidc.recovery_ids'=>[$user->id]]);
        // Reset only the test guard's request-local logged-out flag.
        app('auth')->forgetGuards();
        $this->postJson('https://rp.example.test/auth/login',['email'=>$user->email,'password'=>'native-password'])->assertOk();
        $this->assertAuthenticatedAs($user,'web');
    }

    public function testExpiredStateAndSessionAreDenied(): void
    {
        $provider=$this->provider();
        $attempts=app(Attempts::class);
        $params=$attempts->begin($provider,'browser');
        DB::table('oidc_attempts')->update(['expires_at'=>now()->subSecond()]);
        try {
            $attempts->consume($provider,'browser',$params['state']);
            self::fail('Expired state accepted');
        } catch (Denied $error) {
            self::assertSame('invalid_state',$error->reason);
        }
        $user=$this->user();$link=$this->bind($provider,$user);
        $session=app(Sessions::class)->create($provider,$link,$this->claims());
        $session->expires_at=now()->subSecond();$session->save();
        self::assertFalse(app(Sessions::class)->valid($session->id,$user->id));
    }
}
