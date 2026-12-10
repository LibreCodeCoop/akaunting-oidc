@php($p = $provider ?? null)
@csrf
<p class="muted">{{ trans('oidc::messages.immutable') }}</p>
<div class="two">
    <div><label for="slug">{{ trans('oidc::messages.slug') }}</label><input id="slug" name="slug" value="{{ $p?->slug }}" required maxlength="64" pattern="[a-z][a-z0-9-]{0,63}" @readonly($p !== null)></div>
    <div><label for="label">{{ trans('oidc::messages.label') }}</label><input id="label" name="label" value="{{ $p?->label }}" maxlength="120" required></div>
    <div><label for="button_text">{{ trans('oidc::messages.button_text') }}</label><input id="button_text" name="button_text" value="{{ $p?->button_text }}" maxlength="120"></div>
    <div><label for="icon">{{ trans('oidc::messages.icon') }}</label><select id="icon" name="icon">@foreach(['key','cloud','shield','account'] as $icon)<option value="{{ $icon }}" @selected(($p?->icon ?? 'key') === $icon)>{{ $icon }}</option>@endforeach</select></div>
</div>
<label for="issuer">{{ trans('oidc::messages.issuer') }}</label><input id="issuer" name="issuer" type="url" value="{{ $p?->issuer }}" required maxlength="2048" @readonly($p !== null)>
<label for="discovery_url">{{ trans('oidc::messages.discovery_url') }}</label><input id="discovery_url" name="discovery_url" type="url" value="{{ $p?->discovery_url }}" maxlength="2048">
<label for="client_id">{{ trans('oidc::messages.client_id') }}</label><input id="client_id" name="client_id" value="{{ $p?->client_id }}" required maxlength="255" @readonly($p !== null)>
<label for="client_secret">{{ trans('oidc::messages.client_secret') }}</label><input id="client_secret" name="client_secret" type="password" autocomplete="new-password" maxlength="4096" @required($p === null)>
@if($p)<p class="muted">{{ trans('oidc::messages.secret_help') }}</p>@endif
<div class="two">
    <div><label for="auth_method">{{ trans('oidc::messages.auth_method') }}</label><select id="auth_method" name="auth_method">@foreach(\Modules\Oidc\Domain\Protocol::AUTH_METHODS as $method)<option value="{{ $method }}" @selected(($p?->auth_method ?? 'client_secret_basic') === $method)>{{ $method }}</option>@endforeach</select></div>
    <div><label for="signing_alg">{{ trans('oidc::messages.signing_alg') }}</label><select id="signing_alg" name="signing_alg">@foreach(\Modules\Oidc\Domain\Protocol::ALGORITHMS as $alg)<option value="{{ $alg }}" @selected(($p?->signing_alg ?? 'RS256') === $alg)>{{ $alg }}</option>@endforeach</select></div>
</div>
<label for="scopes">{{ trans('oidc::messages.scopes') }}</label><input id="scopes" name="scopes" value="{{ $p?->scopes ?? 'openid profile email' }}" required maxlength="500">
<label for="endpoint_origins">{{ trans('oidc::messages.endpoint_origins') }}</label><textarea id="endpoint_origins" name="endpoint_origins" rows="3">{{ implode("\n", $p?->endpoint_origins ?? []) }}</textarea>
<label for="group_claim">{{ trans('oidc::messages.group_claim') }}</label><input id="group_claim" name="group_claim" value="{{ $p?->group_claim ?? 'groups' }}" required maxlength="100">
<label for="required_groups">{{ trans('oidc::messages.required_groups') }}</label><textarea id="required_groups" name="required_groups" rows="3">{{ implode("\n", $p?->required_groups ?? []) }}</textarea>
<div class="two">
    <div><label for="required_acr">{{ trans('oidc::messages.required_acr') }}</label><input id="required_acr" name="required_acr" value="{{ $p?->required_acr }}" maxlength="255"></div>
    <div><label for="max_age">{{ trans('oidc::messages.max_age') }}</label><input id="max_age" name="max_age" type="number" min="0" max="86400" value="{{ $p?->max_age }}"></div>
    <div><label for="session_seconds">{{ trans('oidc::messages.session_seconds') }}</label><input id="session_seconds" name="session_seconds" type="number" min="300" max="86400" value="{{ $p?->session_seconds ?? 14400 }}" required></div>
</div>
@foreach(['enabled','rp_logout','backchannel_logout','revoke_tokens'] as $flag)
    <label><input type="checkbox" name="{{ $flag }}" value="1" @checked($p?->{$flag})>{{ trans('oidc::messages.' . $flag) }}</label>
@endforeach
<details {{ $p?->auto_provision ? "open" : "" }}>
    <summary>{{ trans('oidc::messages.auto_provision') }}</summary>
    <p class="muted">{{ trans('oidc::messages.jit_warning') }}</p>
    <label><input type="checkbox" name="auto_provision" value="1" @checked($p?->auto_provision)>{{ trans('oidc::messages.auto_provision') }}</label>
    <label for="provisioner_id">{{ trans('oidc::messages.provisioner_id') }}</label><input id="provisioner_id" name="provisioner_id" type="number" min="1" value="{{ $p?->provisioner_id }}">
    <label for="group_mapping">{{ trans('oidc::messages.group_mapping') }}</label>
    <p class="muted">{{ trans('oidc::messages.mapping_example') }}</p>
    <textarea id="group_mapping" name="group_mapping" rows="6">{{ json_encode($p?->group_mapping ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</textarea>
</details>
@include('oidc::admin.password')
<button type="submit">{{ trans('oidc::messages.save') }}</button>
