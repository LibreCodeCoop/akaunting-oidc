<?php
declare(strict_types=1);

namespace Modules\Oidc\Tests;

use Modules\Oidc\Domain\Attempts;
use Modules\Oidc\Domain\Protocol;
use Modules\Oidc\Support\Denied;
use Modules\Oidc\Support\OriginPolicy;
use Modules\Oidc\Tests\Fixtures\IdentityProvider;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProtocolTest extends TestCase
{
    public function testCodeFlowUsesPkceNonceAndValidatedUserInfo(): void
    {
        $provider = $this->provider(['max_age'=>300,'required_acr'=>'urn:example:mfa']);
        $idp = new IdentityProvider();
        $protocol = new Protocol($idp);
        $attempt = app(Attempts::class)->begin($provider, 'browser-session');
        $params = $idp->acceptAuthorization($protocol->authorizationUrl($provider,$attempt));
        self::assertSame('code',$params['response_type']);
        self::assertSame('S256',$params['code_challenge_method']);
        self::assertSame($attempt['nonce'],$params['nonce']);
        self::assertSame('https://rp.example.test/oidc/callback/idp',$params['redirect_uri']);
        self::assertArrayNotHasKey('client_secret',$params);
        self::assertArrayNotHasKey('code_verifier',$params);
        $claims = $protocol->exchange($provider,$attempt,'authorization-code',IdentityProvider::ISSUER);
        self::assertSame(IdentityProvider::SUBJECT,$claims['subject']);
        self::assertSame(['Accounting'],$claims['groups']);
        self::assertTrue($claims['email_verified']);
        self::assertSame(IdentityProvider::ACCESS,$claims['access_token']);
        self::assertNotNull($claims['id_token']);
        self::assertContains(['POST','/token'],$idp->requests);
        self::assertContains(['GET','/userinfo'],$idp->requests);
        $logout = $protocol->remoteLogout($provider,$claims['id_token'],$claims['access_token']);
        self::assertTrue($idp->revoked);
        self::assertStringStartsWith(IdentityProvider::ISSUER.'/logout?',$logout);
    }

    public function testDiscoveryRejectsUntrustedTokenEndpointBeforeSendingCredentials(): void
    {
        $provider = $this->provider();
        $idp = new IdentityProvider();
        $idp->metadata['token_endpoint']='https://evil.example.test/token';
        try {
            (new Protocol($idp))->inspect($provider);
            self::fail('Untrusted endpoint accepted');
        } catch (Denied $error) {
            self::assertSame('untrusted_origin',$error->reason);
        }
        self::assertSame([['GET','/.well-known/openid-configuration']],$idp->requests);
    }

    public function testUserInfoCannotChangeSubject(): void
    {
        $provider = $this->provider();
        $idp = new IdentityProvider();
        $protocol = new Protocol($idp);
        $attempt = app(Attempts::class)->begin($provider,'browser');
        $idp->acceptAuthorization($protocol->authorizationUrl($provider,$attempt));
        $idp->profileOverrides=['sub'=>'different-subject'];
        $this->expectException(\Facile\OpenIDClient\Exception\RuntimeException::class);
        $protocol->exchange($provider,$attempt,'authorization-code',IdentityProvider::ISSUER);
    }

    public function testRequiredGroupDeniesEvenValidSignature(): void
    {
        $provider = $this->provider();
        $idp = new IdentityProvider();
        $protocol = new Protocol($idp);
        $attempt = app(Attempts::class)->begin($provider,'browser');
        $idp->acceptAuthorization($protocol->authorizationUrl($provider,$attempt));
        $idp->profileOverrides=['groups'=>['Unrelated']];
        $this->expectExceptionMessage('group_required');
        $protocol->exchange($provider,$attempt,'authorization-code',IdentityProvider::ISSUER);
    }

    public function testSignedLogoutTokenAndWrongAudience(): void
    {
        $provider = $this->provider();
        $idp = new IdentityProvider();
        $protocol = new Protocol($idp);
        $claims = $protocol->logoutClaims($provider,$idp->logoutJwt());
        self::assertSame('test-sid',$claims['sid']);
        self::assertSame(IdentityProvider::SUBJECT,$claims['subject']);
        $this->expectExceptionMessage('invalid_audience');
        $protocol->logoutClaims($provider,$idp->logoutJwt(['aud'=>'other-client']));
    }

    public static function invalidUrls(): array
    {
        return [
            ['http://idp.example.test'], ['https://idp.example.test@evil.example.test'],
            ['https://127.0.0.1'], ['https://[::1]'], ['https://idp.example.test/#fragment'],
            ['https://idp.example.test\\@evil.example.test'], ['https://idp.example.test/path with space'],
            ['https://localhost'], ['https://idp.example.test:444'],
        ];
    }

    #[DataProvider('invalidUrls')]
    public function testOriginPolicyRejectsUntrustedUrl(string $url): void
    {
        $this->expectException(Denied::class);
        OriginPolicy::requireAllowed($url,[IdentityProvider::ISSUER]);
    }
}
