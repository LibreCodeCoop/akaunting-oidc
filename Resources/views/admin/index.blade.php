@extends('oidc::admin.layout')
@section('content')
<p class="muted">{{ trans('oidc::messages.setup') }}</p>
<section>
    <h2>{{ trans('oidc::messages.providers') }}</h2>
    <div class="table"><table><thead><tr><th>{{ trans('oidc::messages.label') }}</th><th>{{ trans('oidc::messages.issuer') }}</th><th>{{ trans('oidc::messages.enabled') }}</th></tr></thead><tbody>
    @forelse($providers as $provider)
        <tr><td><a href="{{ route('oidc.admin.show', ['slug' => $provider->slug]) }}">{{ $provider->label }}</a></td><td>{{ $provider->issuer }}</td><td>{{ trans('oidc::messages.' . ($provider->enabled ? 'yes' : 'no')) }}</td></tr>
    @empty<tr><td colspan="3">{{ trans('oidc::messages.none') }}</td></tr>@endforelse
    </tbody></table></div>
    {{ $providers->links() }}
</section>
<section>
    <h2>{{ trans('oidc::messages.new_provider') }}</h2>
    <form action="{{ route('oidc.admin.create') }}" method="post">@include('oidc::admin.form', ['provider'=>null])</form>
</section>
<section>
    <h2>{{ trans('oidc::messages.audit') }}</h2>
    <div class="table"><table><thead><tr>@foreach(['time','event','result','provider_id','user_id','actor'] as $field)<th>{{ trans('oidc::messages.' . $field) }}</th>@endforeach</tr></thead><tbody>
    @forelse($audit as $entry)<tr><td>{{ $entry->created_at }}</td><td>{{ $entry->event }}</td><td>{{ $entry->result }}</td><td>{{ $entry->provider_id }}</td><td>{{ $entry->user_id }}</td><td>{{ $entry->actor_id }}</td></tr>
    @empty<tr><td colspan="6">{{ trans('oidc::messages.none') }}</td></tr>@endforelse
    </tbody></table></div>
</section>
@endsection
