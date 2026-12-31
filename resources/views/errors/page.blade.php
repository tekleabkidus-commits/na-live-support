{{-- The page a person sees when there is no page (Doc 16 FR-01, H-29): in the company's look and language, with one
     way on. It asks for nothing that may be the thing that is broken: no built file, no script, and a look that cannot
     be read is left out. --}}
@php
    $code = (string) $code;
    $brand = app(App\Domain\Branding\PageLook::class);
    $look = $brand->head(request());
    $facts = $brand->mark(request());
    $wanted = request()->cookies->get(App\Http\Middleware\ApplyUserLocale::LOCALE_COOKIE);
    $locale = request()->user() === null && in_array($wanted, ['en', 'am'], true) ? $wanted : app()->getLocale();
    $say = static fn (string $key): string => (string) __("errors.{$code}.{$key}", [], $locale);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', $locale) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $say('title') }}{{ $look['title'] === '' ? '' : ' · '.$look['title'] }}</title>
    @include('brand.icons')
    <style nonce="{{ request()->attributes->get('csp_nonce') }}">
        {!! (string) @file_get_contents(resource_path('css/design-tokens.css')) !!}
        {!! $look['css'] !!}
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px 16px; background: var(--ds-page-bg); color: var(--ds-text-primary); font: 15px/1.6 var(--brand-font, Inter), 'Noto Sans Ethiopic', system-ui, sans-serif; }
        main { width: 100%; max-width: 440px; padding: 32px 28px; background: var(--ds-panel-bg); border: 1px solid var(--ds-border); border-radius: 14px; }
        .mark { display: block; margin-block-end: 22px; font-weight: 650; overflow-wrap: anywhere; }
        .mark img { display: block; height: 32px; max-width: 200px; object-fit: contain; object-position: left center; }
        h1 { margin: 0 0 8px; font-size: 21px; line-height: 1.3; }
        p { margin: 0; color: var(--ds-text-secondary); }
        a { display: inline-flex; align-items: center; min-height: 44px; margin-block-start: 22px; padding: 0 18px; border-radius: 9px; background: var(--ds-accent); color: var(--ds-accent-contrast); font-weight: 600; text-decoration: none; }
        a:focus-visible { outline: 3px solid var(--ds-focus-ring); outline-offset: 2px; }
        small { display: block; margin-block-start: 22px; color: var(--ds-text-secondary); }
    </style>
</head>
<body>
    <main data-testid="error-page" data-code="{{ $code }}">
        @if ($facts !== null)
            <span class="mark">@if ($facts['logo'] !== null)<img src="{{ $facts['logo'] }}" alt="{{ $facts['product'] }}">@else{{ $facts['product'] }}@endif</span>
        @endif
        <h1>{{ $say('title') }}</h1>
        <p>{{ $say('body') }}</p>
        <a href="{{ $code === '419' ? '/login' : '/' }}">{{ $say('action') }}</a>
        <small>{{ __('errors.code', ['code' => $code], $locale) }}</small>
    </main>
</body>
</html>
