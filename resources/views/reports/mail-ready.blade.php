{{-- Doc 15 FR-17: a scheduled report is ready. The link only, never a number. Same rules as mail/auth/invitation. --}}
<!DOCTYPE html>
<html>
<body style="font-family: sans-serif; color: #1a1a1a; max-inline-size: 36em; margin-inline: auto; padding: 1.5em;">
    <p>{{ __('reports_exports.mail.line', ['name' => $name, 'workspace' => $workspace]) }}</p>

    <p style="margin-block: 2em;">
        <a href="{{ $link }}"
           style="background: #1a1a1a; color: #ffffff; padding: 0.75em 1.5em; text-decoration: none; border-radius: 4px;">
            {{ __('reports_exports.mail.action') }}
        </a>
    </p>

    <p>{{ __('reports_exports.mail.sign_in') }}</p>
    @if($until !== null)<p>{{ __('reports_exports.mail.until', ['day' => $until]) }}</p>@endif

    <p style="color: #6a6a6a; font-size: 0.85em; margin-block-start: 2em;">
        {{ __('reports_exports.mail.fallback') }}<br>
        <span style="word-break: break-all;">{{ $link }}</span>
    </p>
</body>
</html>
