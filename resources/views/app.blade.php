@php($look = app(App\Domain\Branding\PageLook::class)->head(request()))
<!DOCTYPE html>
{{-- §14/§13: the document language follows the request locale (user hop, or the
     guest cookie behind the login card's switcher) — assistive tech reads
     pronunciation from this attribute, so a hardcoded "en" would misread every
     Amharic render. --}}
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <title inertia>{{ $look['title'] }}</title>
        @include('brand.icons')
        @vite(['resources/css/app.css', 'resources/js/app.ts'])
        {{-- Doc 16 §12: the company's colors, after the platform's own. Values only: nothing in here moves anything. --}}
        <style id="brand-look" nonce="{{ request()->attributes->get('csp_nonce') }}">{!! $look['css'] !!}</style>
        @inertiaHead
    </head>
    <body class="antialiased{{ $look['preview'] ? ' previewing' : '' }}" data-load-failed="{{ __('auth.login.error_fallback') }}">
        @if ($look['preview'])
            @include('brand.preview-banner')
        @endif
        @inertia
    </body>
</html>
