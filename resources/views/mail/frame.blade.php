{{-- Doc 16 T-02 (B7-S09, B7-S14): the one frame of every email. Tables and inline values, because that is
     what mail programs read; 600 px wide at most and flowing under it. No script, no form, no outside style
     and no picture but the company's mark. The words come from `emails.*` in the reader's language. --}}
<!DOCTYPE html>
<html lang="{{ $language }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="supported-color-schemes" content="light dark">
    <title>{{ $subject }}</title>
</head>
@php($face = "font-family: 'Noto Sans Ethiopic', 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;")
<body style="margin: 0; padding: 0; background-color: #f4f3f1;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #f4f3f1;">
    <tr>
        <td align="center" style="padding: 24px 12px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 600px; background-color: #ffffff; border: 1px solid #e5e2db; border-radius: 10px;">
                <tr>
                    <td style="padding: 20px 28px; border-bottom: 1px solid #e5e2db; {{ $face }}">
                        @if ($frame->logo !== null)
                            <img src="{{ $frame->logo }}" alt="{{ $frame->product }}" height="32" style="display: block; height: 32px; width: auto; max-width: 240px; border: 0;">
                        @else
                            <span style="font-size: 16px; font-weight: 600; color: #1d1c18;">{{ $frame->product }}</span>
                        @endif
                    </td>
                </tr>
                <tr>
                    <td style="padding: 28px; {{ $face }} font-size: 15px; line-height: 1.6; color: #1d1c18; overflow-wrap: anywhere;">
                        <h1 style="margin: 0 0 14px; font-size: 20px; line-height: 1.35; font-weight: 600; color: #1d1c18;">{{ $title }}</h1>
                        @foreach ($keys['before'] as $name)
                            <p style="margin: 0 0 16px;">{!! $rich($name) !!}</p>
                        @endforeach
                        @if ($facts !== [])
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 0 0 18px; background-color: #f6f5f2; border: 1px solid #e5e2db; border-radius: 8px;">
                                <tr>
                                    <td style="padding: 12px 16px; {{ $face }} font-size: 14px; line-height: 1.8; color: #1d1c18;">
                                        @foreach ($facts as $fact)
                                            <span style="color: #6b675d;">{{ $fact['label'] }}</span> · {{ $fact['value'] }}@if (! $loop->last)<br>@endif
                                        @endforeach
                                    </td>
                                </tr>
                            </table>
                        @endif
                        @foreach ($chat as $line)
                            <p style="margin: 0 0 12px; padding: 10px 14px; background-color: #f6f5f2; border-radius: 8px;"><span style="font-size: 12px; color: #6b675d;">{{ $line['who'] }} · {{ $line['at'] }}</span><br>{!! nl2br(e($line['text'])) !!}</p>
                        @endforeach
                        @if ($link !== '')
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 6px 0 20px;">
                                <tr>
                                    <td style="background-color: {{ $frame->primary }}; border-radius: 8px;">
                                        <a href="{{ $link }}" style="display: inline-block; padding: 12px 22px; {{ $face }} font-size: 15px; font-weight: 600; color: #ffffff; text-decoration: none;">{{ $action }}</a>
                                    </td>
                                </tr>
                            </table>
                            <p style="margin: 0 0 16px; font-size: 13px; color: #4a4842;">{{ $paste }}<br><span style="word-break: break-all; color: #1d1c18;">{{ $link }}</span></p>
                        @endif
                        @foreach ($keys['after'] as $name)
                            <p style="margin: 0 0 12px; font-size: 14px; color: #4a4842;">{!! $rich($name) !!}</p>
                        @endforeach
                    </td>
                </tr>
                <tr>
                    <td style="padding: 18px 28px; border-top: 1px solid #e5e2db; {{ $face }} font-size: 12px; line-height: 1.6; color: #6b675d; overflow-wrap: anywhere;">
                        @if ($frame->address !== '')
                            {!! nl2br(e($frame->address)) !!}<br>
                        @endif
                        @if ($frame->legal !== '')
                            {{ $frame->legal }}<br>
                        @endif
                        @foreach ($frame->links as $item)
                            <a href="{{ $item['url'] }}" style="color: #4a4842;">{{ $item['label'] }}</a>@if (! $loop->last) · @endif
                        @endforeach
                        @if ($frame->links !== [])
                            <br>
                        @endif
                        {{ $frame->copyright !== '' ? $frame->copyright : $frame->product }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
