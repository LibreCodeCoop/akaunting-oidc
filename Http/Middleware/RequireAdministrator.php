<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Modules\Oidc\Domain\NativeUsers;

final class RequireAdministrator
{
    public function __construct(private readonly NativeUsers $users)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $user = Auth::guard('web')->user();
        abort_unless($this->users->isAdministrator($user), 403);
        // Configuration changes can redirect credentials to a new IdP. Require
        // explicit recent proof of the local administrator's password, plus CSRF.
        if (!$request->isMethodSafe()) {
            $password = $request->request->all()['current_password'] ?? null;
            if (!is_string($password) || strlen($password) > 1024 || !Hash::check($password, $user->getAuthPassword())) {
                abort(403, 'Administrator authentication required.');
            }
            $request->request->remove('current_password');
        }
        return $next($request);
    }
}
