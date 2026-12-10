<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Modules\Oidc\Domain\NativeUsers;
use Modules\Oidc\Domain\Sessions;
use Modules\Oidc\Models\Identity;

final class EnforceSession
{
    public function __construct(private readonly Sessions $sessions, private readonly NativeUsers $users)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        if (!$request->hasSession()) {
            return $next($request);
        }
        $guard = Auth::guard('web');
        $marker = $request->session()->get(Sessions::MARKER);
        if ($marker !== null) {
            $user = $guard->user();
            if (!is_string($marker) || !$this->users->eligible($user)
                || !$this->sessions->valid($marker, (int) $user->getAuthIdentifier())) {
                return $this->deny($request, is_string($marker) ? $marker : null);
            }
        } elseif (config('oidc.enabled') && Schema::hasTable('oidc_identities') && $guard->check()
            && $this->localBlocked((int) $guard->id())) {
            return $this->deny($request, null);
        }

        $response = $next($request);

        // Native Akaunting POST /auth/login can establish a session during the
        // downstream action. Recheck before returning its response or cookies.
        if ($request->session()->get(Sessions::MARKER) === null && config('oidc.enabled')
            && Schema::hasTable('oidc_identities') && $guard->check()
            && $this->localBlocked((int) $guard->id())) {
            return $this->deny($request, null);
        }
        return $response;
    }

    private function localBlocked(int $userId): bool
    {
        if (in_array($userId, (array) config('oidc.recovery_ids'), true)
            || in_array($userId, (array) config('oidc.admin_ids'), true)) {
            return false;
        }
        // Disabled links continue to deny local fallback until an admin
        // explicitly clears oidc_only; disabling an IdP is not offboarding.
        return Identity::where('user_id', $userId)->where('oidc_only', true)->exists();
    }

    private function deny(Request $request, ?string $marker)
    {
        if ($marker !== null && Schema::hasTable('oidc_sessions')) {
            $this->sessions->revoke($marker);
        }
        $request->session()->forget(Sessions::MARKER);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['success' => false, 'error' => true, 'message' => trans('oidc::messages.login_failed')], 401);
        }
        return redirect()->route('login')->with('oidc_error', trans('oidc::messages.login_failed'));
    }
}
