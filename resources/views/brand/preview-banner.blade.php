{{-- B7-S18: the platform's own strip over a page in the draft look. Its colors are fixed in app.css and
     belong to light and dark, never to the draft: a bad draft cannot hide the sign that says it is one. --}}
<div class="preview-strip" role="status" data-testid="preview-banner">
    <strong>{{ __('branding.preview.title') }}</strong>
    <span>{{ __('branding.preview.only_you') }}<span class="preview-more">{{ __('branding.preview.no_one_else') }}</span></span>
    <span class="preview-saved">{{ $look['preview']['saved'] }}</span>
    <form method="post" action="/admin/settings/branding/preview/exit">
        @csrf
        <button type="submit" data-testid="preview-exit">{{ __('branding.preview.exit') }}</button>
    </form>
</div>
