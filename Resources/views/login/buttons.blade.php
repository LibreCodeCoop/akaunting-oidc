@if(session('oidc_error'))
    <p class="text-red-600 my-2" role="alert">{{ session('oidc_error') }}</p>
@endif
@foreach($providers as $provider)
    <a href="{{ route('oidc.login', ['slug' => $provider->slug]) }}" class="flex items-center justify-center gap-2 border border-gray-300 rounded-lg px-4 py-2 my-2 w-full" rel="noreferrer">
        <span class="material-icons" aria-hidden="true">{{ ['key'=>'vpn_key','cloud'=>'cloud','shield'=>'security','account'=>'account_circle'][$provider->icon] ?? 'vpn_key' }}</span>
        {{ $provider->button_text ?: trans('oidc::messages.continue_with', ['provider' => $provider->label]) }}
    </a>
@endforeach
