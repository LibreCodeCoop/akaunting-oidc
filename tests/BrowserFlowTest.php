<?php
declare(strict_types=1);

namespace Modules\Oidc\Tests;

use Modules\Oidc\Domain\Protocol;
use Modules\Oidc\Domain\Sessions;
use Modules\Oidc\Models\OidcSession;
use Modules\Oidc\Tests\Fixtures\IdentityProvider;
use PHPUnit\Framework\Attributes\DataProvider;

final class BrowserFlowTest extends TestCase
{
    private function start(IdentityProvider $idp): array
    {
        $this->app->instance(Protocol::class, new Protocol($idp));
        $response = $this->get('https://rp.example.test/oidc/login/idp');
        $response->assertStatus(302);
        $params = $idp->acceptAuthorization($response->headers->get('Location'));
        self::assertNotEmpty($params['state']);
        $cookie = $response->getCookie(config('session.cookie'), false);
        self::assertNotNull($cookie);
        $this->withUnencryptedCookie(config('session.cookie'), $cookie->getValue());
        $this->app['auth']->forgetGuards();
        return $params;
    }

    public function testNativeWebSessionAndBackchannelRevocation(): void
    {
        $provider = $this->provider();
        $user = $this->user();
        $this->bind($provider, $user);
        $idp = new IdentityProvider();
        $params = $this->start($idp);
        $response = $this->get('https://rp.example.test/oidc/callback/idp?'.http_build_query([
            'state'=>$params['state'],'code'=>'authorization-code','iss'=>IdentityProvider::ISSUER,
        ]));
        $response->assertRedirect('/1/dashboard');
        $this->assertAuthenticatedAs($user,'web');
        $session = OidcSession::firstOrFail();
        self::assertSame($user->id,$session->user_id);
        self::assertTrue(app(Sessions::class)->valid($session->id,$user->id));
        $cookie = $response->getCookie(config('session.cookie'),false);
        self::assertNotNull($cookie);
        $this->withUnencryptedCookie(config('session.cookie'),$cookie->getValue());
        $this->app['auth']->forgetGuards();
        $this->get('https://rp.example.test/1/dashboard')->assertOk()->assertJson(['user'=>$user->id,'company'=>1]);
        $this->get('https://rp.example.test/2/dashboard')->assertForbidden();
        $this->post('https://rp.example.test/oidc/backchannel/idp',['logout_token'=>$idp->logoutJwt()])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->get('https://rp.example.test/1/dashboard')->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    public static function invalidTokens(): array
    {
        return [
            'invalid signature'=>[['badSignature'=>true],[]],
            'wrong nonce'=>[[],['nonce'=>'wrong']],
            'wrong audience'=>[[],['aud'=>'other-client']],
            'wrong issuer'=>[[],['iss'=>'https://other.example.test']],
            'expired'=>[[],['exp'=>1]],
            'incorrect access token hash'=>[[],['at_hash'=>'wrong']],
        ];
    }

    #[DataProvider('invalidTokens')]
    public function testInvalidTokenNeverEstablishesSession(array $flags,array $claims): void
    {
        $provider=$this->provider();
        $this->bind($provider,$this->user());
        $idp=new IdentityProvider();
        foreach ($flags as $key=>$value) {
            $idp->{$key}=$value;
        }
        $idp->claimOverrides=$claims;
        $params=$this->start($idp);
        $this->get('https://rp.example.test/oidc/callback/idp?'.http_build_query([
            'state'=>$params['state'],'code'=>'authorization-code','iss'=>IdentityProvider::ISSUER,
        ]))->assertRedirect(route('login'));
        $this->assertGuest('web');
        self::assertSame(0,OidcSession::count());
    }
}
