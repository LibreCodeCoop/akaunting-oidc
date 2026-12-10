<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ trans('oidc::messages.admin') }} — Akaunting</title>
    <style>
        body{font:16px/1.5 system-ui,sans-serif;color:#20232a;background:#f7f8fa;margin:0}
        main{max-width:1100px;margin:2rem auto;padding:0 1rem 2rem}
        section,fieldset{background:white;border:1px solid #d2d6dc;border-radius:8px;margin:1rem 0;padding:1rem}
        h1,h2,h3{line-height:1.25}label{display:block;font-weight:600;margin:.7rem 0 .25rem}
        input:not([type=checkbox]),select,textarea{box-sizing:border-box;width:100%;max-width:700px;padding:.5rem;border:1px solid #a5a9b1;border-radius:4px;font:inherit}
        input[type=checkbox]{margin-right:.4rem} button{background:#17604d;border:0;color:white;padding:.5rem 1rem;border-radius:4px;font:inherit;cursor:pointer;margin-top:.6rem}
        a{color:#14544e}a:focus-visible,button:focus-visible,input:focus-visible,select:focus-visible,textarea:focus-visible{outline:3px solid #228be6;outline-offset:2px}
        .table{overflow-x:auto}table{border-collapse:collapse;width:100%}td,th{text-align:left;border-bottom:1px solid #ddd;padding:.5rem;vertical-align:top}
        code{overflow-wrap:anywhere}.alert{background:#fff6d8;padding:.8rem;border-left:4px solid #b8860b}.ok{background:#e6f5ec;padding:.8rem}.muted{color:#545a65}
        .two{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1rem}
        details{margin:1rem 0}summary{cursor:pointer;font-weight:600}
    </style>
</head>
<body><main>
    <nav><a href="{{ url('/') }}">{{ trans('oidc::messages.home') }}</a> · <a href="{{ route('oidc.admin.index') }}">{{ trans('oidc::messages.back') }}</a></nav>
    <h1>{{ trans('oidc::messages.admin') }}</h1>
    @if(session('oidc_error'))<p role="alert" class="alert">{{ session('oidc_error') }}</p>@endif
    @if(session('oidc_success'))<p role="status" class="ok">{{ session('oidc_success') }}</p>@endif
    @yield('content')
</main></body>
</html>
