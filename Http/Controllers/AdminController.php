<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\Oidc\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Oidc\Domain\NativeUsers;
use Modules\Oidc\Domain\Protocol;
use Modules\Oidc\Domain\ProviderSettings;
use Modules\Oidc\Domain\Sessions;
use Modules\Oidc\Models\Identity;
use Modules\Oidc\Models\OidcSession;
use Modules\Oidc\Models\Provider;
use Modules\Oidc\Support\Audit;
use Modules\Oidc\Support\Denied;
use Modules\Oidc\Support\OriginPolicy;
use Throwable;

final class AdminController extends Controller
{
    public function __construct(private readonly NativeUsers $users, private readonly Protocol $protocol, private readonly Sessions $sessions)
    {
    }

    private function actor(): int
    {
        return (int) Auth::guard('web')->id();
    }

    private function installed(): void
    {
        abort_unless(Schema::hasTable('oidc_providers'), 503, 'Install OIDC migrations first.');
    }

    public function index()
    {
        $this->installed();
        return response()->view('oidc::admin.index', [
            'providers' => Provider::orderBy('label')->paginate(25),
            'audit' => DB::table('oidc_audit_events')->orderByDesc('id')->limit(50)->get(),
        ])->header('Cache-Control', 'no-store');
    }

    public function show(string $slug)
    {
        $this->installed();
        $provider = Provider::where('slug', $slug)->firstOrFail();
        return response()->view('oidc::admin.provider', [
            'provider' => $provider,
            'callback' => OriginPolicy::callback($slug),
            'backchannel' => OriginPolicy::baseUrl() . '/oidc/backchannel/' . $slug,
            'logoutReturn' => OriginPolicy::baseUrl() . '/oidc/logged-out',
            'identities' => $provider->identities()->orderBy('id')->paginate(25),
            'sessions' => OidcSession::where('provider_id', $provider->id)->whereNull('revoked_at')
                ->where('expires_at', '>', now())->orderByDesc('created_at')->limit(100)->get(),
        ])->header('Cache-Control', 'no-store');
    }

    private function mutate(callable $action, string $event, ?string $slug = null)
    {
        $this->installed();
        try {
            $result = $action();
            return $result;
        } catch (Throwable $error) {
            // No exception details, request values or secrets are ever flashed.
            try {
                Audit::record($event, $error instanceof Denied ? $error->reason : 'failed', null, null, $this->actor());
            } catch (Throwable) {
            }
            return redirect()->route($slug === null ? 'oidc.admin.index' : 'oidc.admin.show', $slug === null ? [] : ['slug' => $slug])
                ->with('oidc_error', trans('oidc::messages.settings_failed'));
        }
    }

    public function create(Request $request)
    {
        return $this->mutate(function () use ($request) {
            $data = ProviderSettings::parse($request->request->all());
            $provider = new Provider($data);
            // A newly enabled provider must first pass metadata/key diagnostics.
            if ($provider->enabled) {
                $this->protocol->inspect($provider);
            }
            DB::transaction(function () use ($provider) {
                $provider->save();
                Audit::record('provider_created', 'success', (int) $provider->id, null, $this->actor());
            });
            return redirect()->route('oidc.admin.show', ['slug' => $provider->slug])->with('oidc_success', trans('oidc::messages.saved'));
        }, 'provider_created');
    }

    public function update(Request $request, string $slug)
    {
        return $this->mutate(function () use ($request, $slug) {
            $provider = Provider::where('slug', $slug)->firstOrFail();
            $data = ProviderSettings::parse($request->request->all(), $provider);
            $candidate = clone $provider;
            $candidate->fill($data);
            if ($candidate->enabled) {
                $this->protocol->inspect($candidate);
            }
            DB::transaction(function () use ($provider, $data) {
                $current = Provider::whereKey($provider->id)->lockForUpdate()->firstOrFail();
                if ($current->revision !== $provider->revision) {
                    throw new Denied('provider_changed');
                }
                $current->fill($data);
                $current->revision++;
                $current->save();
                $this->sessions->revokeProvider((int) $current->id);
                Audit::record('provider_updated', 'success', (int) $current->id, null, $this->actor());
            });
            return redirect()->route('oidc.admin.show', ['slug' => $slug])->with('oidc_success', trans('oidc::messages.saved'));
        }, 'provider_updated', $slug);
    }

    public function testProvider(string $slug)
    {
        return $this->mutate(function () use ($slug) {
            $provider = Provider::where('slug', $slug)->firstOrFail();
            $result = $this->protocol->inspect($provider);
            Audit::record('provider_diagnostics', 'success', (int) $provider->id, null, $this->actor());
            return redirect()->route('oidc.admin.show', ['slug' => $slug])->with('oidc_diagnostics', $result);
        }, 'provider_diagnostics', $slug);
    }

    private function protectRecovery(int $id, bool $oidcOnly): void
    {
        if ($oidcOnly && (in_array($id, (array) config('oidc.recovery_ids'), true)
            || in_array($id, (array) config('oidc.admin_ids'), true))) {
            throw new Denied('recovery_account');
        }
    }

    public function bind(Request $request, string $slug)
    {
        return $this->mutate(function () use ($request, $slug) {
            $subject = Protocol::subject($request->input('subject'));
            $id = filter_var($request->input('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $oidcOnly = $request->boolean('oidc_only');
            if (!$id || !$this->users->eligible($this->users->find($id))) {
                throw new Denied('account_denied');
            }
            $this->protectRecovery($id, $oidcOnly);
            DB::transaction(function () use ($slug, $subject, $id, $oidcOnly) {
                $provider = Provider::where('slug', $slug)->lockForUpdate()->firstOrFail();
                $hash = Identity::key($provider->issuer, $subject);
                if (Identity::where('identity_hash', $hash)->exists() || Identity::where('provider_id', $provider->id)->where('user_id', $id)->exists()) {
                    throw new Denied('identity_collision');
                }
                Identity::create(['provider_id' => $provider->id, 'user_id' => $id, 'subject' => $subject,
                    'identity_hash' => $hash, 'enabled' => true, 'oidc_only' => $oidcOnly]);
                Audit::record('identity_bound', 'success', (int) $provider->id, $id, $this->actor());
            });
            return redirect()->route('oidc.admin.show', ['slug' => $slug])->with('oidc_success', trans('oidc::messages.saved'));
        }, 'identity_bound', $slug);
    }

    public function updateIdentity(Request $request, string $slug, int $identityId)
    {
        return $this->mutate(function () use ($request, $slug, $identityId) {
            DB::transaction(function () use ($request, $slug, $identityId) {
                $provider = Provider::where('slug', $slug)->lockForUpdate()->firstOrFail();
                $identity = $provider->identities()->whereKey($identityId)->lockForUpdate()->firstOrFail();
                $this->protectRecovery($identity->user_id, $request->boolean('oidc_only'));
                if ($request->boolean('enabled') && !$this->users->eligible($this->users->find($identity->user_id))) {
                    throw new Denied('account_denied');
                }
                $identity->enabled = $request->boolean('enabled');
                $identity->oidc_only = $request->boolean('oidc_only');
                $identity->save();
                $this->sessions->revokeIdentity((int) $identity->id);
                Audit::record('identity_updated', 'success', (int) $provider->id, $identity->user_id, $this->actor());
            });
            return redirect()->route('oidc.admin.show', ['slug' => $slug])->with('oidc_success', trans('oidc::messages.saved'));
        }, 'identity_updated', $slug);
    }

    public function revokeSession(string $slug, string $sessionId)
    {
        return $this->mutate(function () use ($slug, $sessionId) {
            $provider = Provider::where('slug', $slug)->firstOrFail();
            $session = OidcSession::where('provider_id', $provider->id)->whereKey($sessionId)->firstOrFail();
            $this->sessions->revoke($session->id);
            Audit::record('session_revoked', 'success', (int) $provider->id, $session->user_id, $this->actor());
            return redirect()->route('oidc.admin.show', ['slug' => $slug])->with('oidc_success', trans('oidc::messages.saved'));
        }, 'session_revoked', $slug);
    }
}
