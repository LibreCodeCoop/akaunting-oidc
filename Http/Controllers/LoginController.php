<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Modules\Oidc\Domain\Attempts;
use Modules\Oidc\Domain\Authentication;
use Modules\Oidc\Domain\Protocol;
use Modules\Oidc\Domain\Sessions;
use Modules\Oidc\Models\OidcSession;
use Modules\Oidc\Models\Provider;
use Modules\Oidc\Support\Audit;
use Modules\Oidc\Support\Denied;
use Modules\Oidc\Support\OriginPolicy;
use Throwable;

final class LoginController extends Controller
{
    public function __construct(
        private readonly Protocol $protocol,
        private readonly Attempts $attempts,
        private readonly Authentication $authentication,
        private readonly Sessions $sessions,
    ) {
    }

    private function active(string $slug): Provider
    {
        abort_unless(config('oidc.enabled') && Schema::hasTable('oidc_providers'), 404);
        return Provider::where('slug', $slug)->where('enabled', true)->firstOrFail();
    }

    private function canonical(Request $request): void
    {
        if (OriginPolicy::origin($request->getSchemeAndHttpHost()) !== OriginPolicy::origin(OriginPolicy::baseUrl())) {
            throw new Denied('invalid_host');
        }
    }

    private function safeFailure(?Provider $provider, Throwable $error, string $event = 'login')
    {
        $reason = $error instanceof Denied ? $error->reason : 'provider_error';
        // Never log the exception, response body, authorization code or JWT.
        try {
            Audit::record($event, $reason, $provider ? (int) $provider->id : null);
        } catch (Throwable) {
            // Database failure must not expose provider secrets in an error page.
        }
        return $this->safe(redirect()->route('login')->with('oidc_error', trans('oidc::messages.login_failed')));
    }

    private function safe($response)
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }

    public function begin(Request $request, string $slug)
    {
        $provider = $this->active($slug);
        if (Auth::guard('web')->check()) {
            return redirect('/');
        }
        try {
            $this->canonical($request);
            $attempt = $this->attempts->begin($provider, $request->session()->getId());
            return $this->safe(redirect()->away($this->protocol->authorizationUrl($provider, $attempt)));
        } catch (Throwable $error) {
            return $this->safeFailure($provider, $error, 'begin');
        }
    }

    public function callback(Request $request, string $slug)
    {
        $provider = $this->active($slug);
        // No identity switching or automatic account linking in a signed-in browser.
        if (Auth::guard('web')->check()) {
            return $this->safe(response('Sign out before authenticating another identity.', 409));
        }
        $session = null;
        $loggedIn = false;
        try {
            $this->canonical($request);
            $state = $request->query('state');
            if (!is_string($state)) {
                throw new Denied('invalid_state');
            }
            $attempt = $this->attempts->consume($provider, $request->session()->getId(), $state);
            $code = $request->query('code');
            $iss = $request->query('iss');
            if ($request->query('error') !== null || !is_string($code) || $code === '' || strlen($code) > 8192
                || ($iss !== null && !is_string($iss))
                || $request->query('access_token') !== null || $request->query('id_token') !== null
                || $request->query('response') !== null) {
                throw new Denied('invalid_callback');
            }
            $claims = $this->protocol->exchange($provider, $attempt, $code, $iss);
            [$user, $session, $landing] = $this->authentication->resolve($provider, $claims);
            // Native SessionGuard establishes the same local ID and fires native
            // Login events. It never trusts a role or user_id from the IdP.
            Auth::guard('web')->login($user, false);
            $loggedIn = true;
            $request->session()->regenerate(true);
            $request->session()->regenerateToken();
            $request->session()->put(Sessions::MARKER, $session->id);
            return $this->safe(redirect()->to($landing));
        } catch (Throwable $error) {
            if ($session !== null) {
                try {
                    $this->sessions->revoke($session->id);
                } catch (Throwable) {
                }
            }
            if ($loggedIn || Auth::guard('web')->check()) {
                try {
                    Auth::guard('web')->logout();
                } finally {
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();
                }
            }
            return $this->safeFailure($provider, $error);
        }
    }

    public function logout(Request $request)
    {
        $marker = $request->session()->get(Sessions::MARKER);
        $session = null;
        // Revoke locally before calling the IdP. Even a database failure must
        // not prevent the native guard and browser session from being cleared.
        try {
            $id = Auth::guard('web')->id();
            $session = is_string($marker) ? OidcSession::with('provider')->find($marker) : null;
            if (!$session || !$id || $session->user_id !== (int) $id) {
                $session = null;
            }
            if ($session !== null) {
                $this->sessions->revoke($session->id);
            }
        } catch (Throwable) {
            $session = null;
        } finally {
            $request->session()->forget(Sessions::MARKER);
            try {
                Auth::guard('web')->logout();
            } finally {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }
        if ($session !== null && $session->provider?->enabled) {
            try {
                $url = $this->protocol->remoteLogout($session->provider, $session->id_token, $session->access_token);
                Audit::record('logout', 'success', (int) $session->provider_id, $session->user_id);
                if ($url !== null) {
                    return $this->safe(redirect()->away($url));
                }
            } catch (Throwable $error) {
                try {
                    Audit::record('logout', 'remote_failed', (int) $session->provider_id, $session->user_id);
                } catch (Throwable) {
                }
            }
        }
        return $this->safe(redirect()->route('login'));
    }

    public function loggedOut()
    {
        // Return target contains no privileged action or untrusted destination.
        return $this->safe(redirect()->route('login'));
    }

    public function backchannel(Request $request, string $slug)
    {
        $provider = $this->active($slug);
        try {
            if (!$provider->backchannel_logout || $request->query('logout_token') !== null) {
                throw new Denied('logout_disabled');
            }
            $token = $request->request->all()['logout_token'] ?? null;
            if (!is_string($token) || $token === '') {
                throw new Denied('invalid_logout_token');
            }
            $claims = $this->protocol->logoutClaims($provider, $token);
            $this->sessions->backchannel($provider, $claims);
            Audit::record('backchannel_logout', 'success', (int) $provider->id);
            return $this->safe(response('', 200));
        } catch (Throwable $error) {
            try {
                Audit::record('backchannel_logout', $error instanceof Denied ? $error->reason : 'provider_error', (int) $provider->id);
            } catch (Throwable) {
            }
            return $this->safe(response('Invalid logout token.', 400));
        }
    }
}
