@if($admin)
    <a class="block px-3 py-2" href="{{ route('oidc.admin.index') }}">{{ trans('oidc::messages.admin') }}</a>
@endif
@if($federated)
    <form method="post" action="{{ route('oidc.logout') }}">
        @csrf
        <button type="submit" class="block px-3 py-2 text-left">{{ trans('oidc::messages.logout') }}</button>
    </form>
@endif
