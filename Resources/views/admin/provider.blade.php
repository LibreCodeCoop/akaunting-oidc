@extends('oidc::admin.layout')
@section('content')
<section>
    <h2>{{ $provider->label }}</h2>
    <dl>
        <dt>{{ trans('oidc::messages.callback') }}</dt><dd><code>{{ $callback }}</code></dd>
        <dt>{{ trans('oidc::messages.backchannel') }}</dt><dd><code>{{ $backchannel }}</code></dd>
        <dt>{{ trans('oidc::messages.logout_return') }}</dt><dd><code>{{ $logoutReturn }}</code></dd>
    </dl>
    <p class="muted">{{ trans('oidc::messages.diagnostics_help') }}</p>
    @if(session('oidc_diagnostics'))
        <dl class="ok">@foreach(session('oidc_diagnostics') as $name=>$value)<dt>{{ $name }}</dt><dd>{{ is_bool($value) ? trans('oidc::messages.' . ($value ? 'yes' : 'no')) : $value }}</dd>@endforeach</dl>
    @endif
    <form action="{{ route('oidc.admin.test', ['slug'=>$provider->slug]) }}" method="post">@csrf @include('oidc::admin.password')<button>{{ trans('oidc::messages.diagnostics') }}</button></form>
</section>
<section>
    <h2>{{ trans('oidc::messages.edit_provider') }}</h2>
    <form action="{{ route('oidc.admin.update', ['slug'=>$provider->slug]) }}" method="post">@include('oidc::admin.form')</form>
</section>
<section>
    <h2>{{ trans('oidc::messages.identities') }}</h2>
    <p class="muted">{{ trans('oidc::messages.binding_help') }}</p>
    <p class="muted">{{ trans('oidc::messages.local_policy_help') }}</p>
    <div class="table"><table><thead><tr><th>{{ trans('oidc::messages.user_id') }}</th><th>{{ trans('oidc::messages.subject') }}</th><th>{{ trans('oidc::messages.edit_provider') }}</th></tr></thead><tbody>
    @forelse($identities as $identity)
        <tr><td>{{ $identity->user_id }}</td><td><code>{{ $identity->subject }}</code></td><td>
            <form method="post" action="{{ route('oidc.admin.identity', ['slug'=>$provider->slug,'identityId'=>$identity->id]) }}">
                @csrf
                <label><input type="checkbox" name="enabled" value="1" @checked($identity->enabled)>{{ trans('oidc::messages.enabled') }}</label>
                <label><input type="checkbox" name="oidc_only" value="1" @checked($identity->oidc_only)>{{ trans('oidc::messages.oidc_only') }}</label>
                @include('oidc::admin.password')<button>{{ trans('oidc::messages.save') }}</button>
            </form>
        </td></tr>
    @empty<tr><td colspan="3">{{ trans('oidc::messages.none') }}</td></tr>@endforelse
    </tbody></table></div>
    {{ $identities->links() }}
    <h3>{{ trans('oidc::messages.bind') }}</h3>
    <form method="post" action="{{ route('oidc.admin.bind', ['slug'=>$provider->slug]) }}">
        @csrf
        <label>{{ trans('oidc::messages.user_id') }}<input type="number" name="user_id" min="1" required></label>
        <label>{{ trans('oidc::messages.subject') }}<input name="subject" maxlength="255" required></label>
        <label><input type="checkbox" name="oidc_only" value="1">{{ trans('oidc::messages.oidc_only') }}</label>
        @include('oidc::admin.password')<button>{{ trans('oidc::messages.bind') }}</button>
    </form>
</section>
<section>
    <h2>{{ trans('oidc::messages.sessions') }}</h2>
    <p class="muted">{{ trans('oidc::messages.revocation_help') }}</p>
    <div class="table"><table><thead><tr><th>{{ trans('oidc::messages.user_id') }}</th><th>{{ trans('oidc::messages.expires') }}</th><th>{{ trans('oidc::messages.revoke') }}</th></tr></thead><tbody>
    @forelse($sessions as $session)
        <tr><td>{{ $session->user_id }}</td><td>{{ $session->expires_at }}</td><td><form method="post" action="{{ route('oidc.admin.revoke', ['slug'=>$provider->slug,'sessionId'=>$session->id]) }}">@csrf @include('oidc::admin.password')<button>{{ trans('oidc::messages.revoke') }}</button></form></td></tr>
    @empty<tr><td colspan="3">{{ trans('oidc::messages.none') }}</td></tr>@endforelse
    </tbody></table></div>
</section>
@endsection
