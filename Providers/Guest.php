<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Providers;

use Illuminate\Auth\Events\Logout;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Modules\Oidc\Console\DisableIdentity;
use Modules\Oidc\Console\Prune;
use Modules\Oidc\Domain\NativeUsers;
use Modules\Oidc\Domain\Sessions;
use Modules\Oidc\Http\Middleware\EnforceSession;
use Modules\Oidc\Models\Provider;
use Throwable;

/**
 * Laravel package discovery registers this provider before any company or user
 * exists. Akaunting's ordinary company module provider cannot handle callbacks.
 */
final class Guest extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/oidc.php', 'oidc');
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/../Routes/web.php');
        $this->loadMigrationsFrom(__DIR__ . '/../Database/Migrations');
        $this->loadViewsFrom(__DIR__ . '/../Resources/views', 'oidc');
        $this->loadTranslationsFrom(__DIR__ . '/../Resources/lang', 'oidc');
        $this->callAfterResolving(\Illuminate\Contracts\Http\Kernel::class, static function ($kernel): void {
            $kernel->appendMiddlewareToGroup('web', EnforceSession::class);
        });

        View::composer('components.layouts.auth.footer', static function ($view): void {
            if (!config('oidc.enabled') || request()->route()?->getName() !== 'login' || Auth::guard('web')->check()
                || !Schema::hasTable('oidc_providers')) {
                return;
            }
            $providers = Provider::where('enabled', true)->orderBy('label')->get(['slug', 'label', 'button_text', 'icon']);
            $view->getFactory()->startPush('footer_start', view('oidc::login.buttons', ['providers' => $providers])->render());
        });

        View::composer(['components.layouts.admin.menu', 'components.layouts.portal.footer'], static function ($view): void {
            if (!Auth::guard('web')->check()) {
                return;
            }
            $admin = app(NativeUsers::class)->isAdministrator(Auth::guard('web')->user());
            $federated = request()->hasSession() && request()->session()->has(Sessions::MARKER);
            if (!$admin && !$federated) {
                return;
            }
            $stack = $view->name() === 'components.layouts.admin.menu' ? 'profile_menu_profile_end' : 'footer_end';
            $view->getFactory()->startPush($stack, view('oidc::login.menu', compact('admin', 'federated'))->render());
        });

        Event::listen(Logout::class, static function (Logout $event): void {
            if ($event->guard !== 'web' || !request()->hasSession()) {
                return;
            }
            $marker = request()->session()->pull(Sessions::MARKER);
            if (is_string($marker)) {
                try {
                    app(Sessions::class)->revoke($marker);
                } catch (Throwable) {
                    // Native logout must still invalidate its local session.
                }
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([Prune::class, DisableIdentity::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('oidc:prune')->daily()->withoutOverlapping();
            });
        }
    }
}
