<!DOCTYPE html>
{{-- The page a customer opens from a link we sent (Doc 14 SEC-05, Doc 10 FR-16 / FR-19, ADR 0086). The reader of
     B3-S04 and the tombstones of B9-S03 §C, as one page: no script, no form, nothing about the person. --}}
<html lang="{{ $language }}" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }}</title>
    @vite('resources/css/customer-page.css')
</head>
<body>
@isset($page['brand'])
    <header class="cp-header">{{ $page['brand'] }}</header>
@endisset
<main class="cp-main" data-state="{{ $page['state'] }}">
    @if($page['state'] === 'article')
        @unless($page['language_matches'])
            <p class="cp-notice" role="note">{{ $line('other_language') }}</p>
        @endunless
        <article lang="{{ $page['article']['language'] }}">
            <h1>{{ $title }}</h1>
            @isset($updated)
                <p class="cp-meta" lang="{{ $language }}">{{ $updated }}</p>
            @endisset
            @foreach($blocks as $block)
                @switch($block['shape'])
                    @case('heading')
                        <h2>{{ $block['text'] }}</h2>
                        @break
                    @case('numbered')
                        <ol>@foreach($block['items'] as $item)<li>{{ $item }}</li>@endforeach</ol>
                        @break
                    @case('list')
                        <ul>@foreach($block['items'] as $item)<li>{{ $item }}</li>@endforeach</ul>
                        @break
                    @case('table')
                        <div class="cp-table" role="region" aria-label="{{ $title }}" tabindex="0">
                            <table>
                                @foreach($block['rows'] as $row)
                                    <tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
                                @endforeach
                            </table>
                        </div>
                        @break
                    @case('image')
                        <img src="{{ $block['src'] }}" alt="{{ $block['text'] }}" loading="lazy">
                        @break
                    @case('missing_image')
                        <p class="cp-meta">{{ $block['text'] }}</p>
                        @break
                    @case('anchor')
                        <span id="{{ $block['text'] }}"></span>
                        @break
                    @case('also_asked')
                        <aside class="cp-callout">
                            <p class="cp-meta">{{ __('kb.blocks.also_asked', [], $page['article']['language']) }}</p>
                            <ul>@foreach($block['items'] as $item)<li>{{ $item }}</li>@endforeach</ul>
                        </aside>
                        @break
                    @case('callout')
                        <aside class="cp-callout"><p>{{ $block['text'] }}</p></aside>
                        @break
                    @default
                        <p>{{ $block['text'] }}</p>
                @endswitch
            @endforeach
        </article>
    @else
        <h1>{{ $line($page['state']) }}</h1>
        @if($page['state'] === 'updated')
            <p class="cp-title">{{ $page['title'] }}</p>
            <p class="cp-meta">{{ $updated ?? $line('older_version') }}</p>
            <p><a class="cp-button" href="{{ $page['current_url'] }}">{{ $line('read_current') }}</a></p>
        @endif
    @endif
</main>
<footer class="cp-footer">{{ $line('still_need') }}</footer>
</body>
</html>
