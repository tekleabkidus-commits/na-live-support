{{-- Doc 15 FR-16, B5-I02: the drawn file. The stamp comes first, the watermark is on every page, and what was left out is
     said at the end. dompdf draws it: tables instead of flex, no variables. Every word comes from reports_exports. --}}
<!DOCTYPE html>
<html lang="{{ $content->language }}">
<head>
    <meta charset="utf-8">
    <title>{{ $content->title }}</title>
    <style>
        @font-face { font-family: 'Ethiopic'; font-weight: normal; font-style: normal; src: url('{{ $fonts }}/NotoSansEthiopic-Regular.ttf') format('truetype'); }
        @font-face { font-family: 'Ethiopic'; font-weight: bold; font-style: normal; src: url('{{ $fonts }}/NotoSansEthiopic-Regular.ttf') format('truetype'); }
        @page { margin: 34px 38px 52px; }
        body { margin: 0; font-family: Helvetica, 'Ethiopic', 'DejaVu Sans'; font-size: 9px; line-height: 1.35; color: #22211D; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 0; vertical-align: top; text-align: left; font-weight: normal; }
        .mark { position: fixed; top: 38%; left: 0; width: 100%; text-align: center; font-size: 58px; font-weight: bold; color: #22211D; opacity: 0.06; transform: rotate(-22deg); }
        .foot { position: fixed; bottom: -30px; left: 0; width: 88%; font-size: 7.5px; color: #6B6860; }
        h1 { margin: 0 0 3px; font-size: 16px; }
        .stamp td { font-size: 8.5px; color: #56534A; }
        .stamp .r { text-align: right; width: 34%; }
        .rule { border-top: 1.2px solid #22211D; margin: 9px 0 4px; }
        h2 { margin: 14px 0 5px; font-size: 11px; page-break-after: avoid; }
        .note { margin: 4px 0 0; font-size: 8px; color: #56534A; }
        .cards td { width: 25%; padding: 4px 10px 6px 0; }
        .cards .l { font-size: 8px; color: #56534A; }
        .cards .v { font-size: 16px; font-weight: bold; }
        .d { font-size: 7.5px; color: #56534A; }
        .grid th { padding: 4px 6px; font-size: 7.5px; font-weight: bold; color: #56534A; border-bottom: 0.8px solid #C2BDB2; }
        .grid td { padding: 4px 6px; border-bottom: 0.5px solid #ECEAE4; }
        .grid .n { text-align: right; }
        .grid .sum td { font-weight: bold; border-top: 0.8px solid #C2BDB2; }
        .grid tr { page-break-inside: avoid; }
        .chart { page-break-inside: avoid; margin-bottom: 6px; }
        .axis td { font-size: 7.5px; color: #6B6860; }
        .key { font-size: 8px; padding-right: 14px; }
        .bar { height: 9px; background: #56534A; }
        .heat td, .heat th { padding: 3px 1px; text-align: center; font-size: 7px; }
        .heat .day { width: 62px; text-align: left; font-size: 8px; }
        .box { margin-top: 14px; padding: 7px 9px; border: 0.8px solid #C2BDB2; page-break-inside: avoid; }
        .box p { margin: 2px 0; }
        .mono { font-family: Courier, 'Ethiopic'; font-size: 7.5px; }
    </style>
</head>
<body>
<div class="mark">{{ $content->watermark }}</div>
<div class="foot">{{ $words->say('file.foot', ['title' => $content->title, 'name' => $content->watermark, 'reference' => $content->reference]) }}</div>

<table class="stamp">
    <tr>
        <td>
            <h1>{{ $content->title }}</h1>
            @foreach($stamp as $line){{ $line }}<br>@endforeach
        </td>
        <td class="r">
            {{ $words->say('file.made_at', ['at' => $content->fact('made')]) }}<br>
            {{ $words->say('file.made_by', ['name' => $content->watermark]) }}<br>
            {{ $content->reference }}
        </td>
    </tr>
</table>
<div class="rule"></div>

@foreach($sections as $section)
    @if($section['title'] !== null)<h2>{{ $section['title'] }}</h2>@endif
    @php($data = $section['data'])
    @if($section['kind'] === 'cards')
        <table class="cards">
            @foreach($data['rows'] as $row)
                <tr>
                    @foreach($row as $card)
                        <td><div class="l">{{ $card['label'] }}</div><div class="v">{{ $card['value'] }}</div>@if($card['delta'] !== null)<div class="d">{{ $card['delta'] }}</div>@endif @if(isset($card['note']))<div class="d">{{ $card['note'] }}</div>@endif</td>
                    @endforeach
                    @for($i = count($row); $i < 4; $i++)<td></td>@endfor
                </tr>
            @endforeach
        </table>
    @elseif($section['kind'] === 'lines')
        @foreach($data['charts'] as $chart)
            <div class="chart">
                <table class="axis"><tr><td>{{ $chart['top'] }}</td></tr></table>
                <img src="{{ $chart['image'] }}" style="width: 100%;" alt="">
                <table class="axis"><tr>
                    <td style="width: 33%">{{ $data['axis'][0] ?? '' }}</td><td style="width: 34%; text-align: center">{{ $data['axis'][1] ?? '' }}</td><td style="width: 33%; text-align: right">{{ $data['axis'][2] ?? '' }}</td>
                </tr></table>
                <div>@foreach($chart['legend'] as $entry)<span class="key"><img src="{{ $entry['swatch'] }}" style="width: 20px" alt=""> {{ $entry['label'] }}</span> @endforeach</div>
            </div>
        @endforeach
    @elseif($section['kind'] === 'bars')
        <table class="grid">
            @if(count($data['heads']) > 1)
                <tr><th style="width: 30%"></th>@foreach($data['heads'] as $head)<th colspan="2">{{ $head }}</th>@endforeach</tr>
            @endif
            @foreach($data['rows'] as $row)
                <tr>
                    <td style="width: 30%">{{ $row['label'] }}</td>
                    @foreach($row['bars'] as $bar)
                        <td><div class="bar" style="width: {{ $bar['width'] }}%"></div></td>
                        <td class="n" style="width: 13%">{{ $bar['text'] }}@if($bar['delta'] !== null)<div class="d">{{ $bar['delta'] }}</div>@endif</td>
                    @endforeach
                </tr>
            @endforeach
        </table>
    @elseif($section['kind'] === 'heatmap')
        @if($data['rows'] !== [])
        <table class="heat">
            <tr><th class="day"></th>@for($hour = 0; $hour < 24; $hour++)<th>{{ sprintf('%02d', $hour) }}</th>@endfor</tr>
            @foreach($data['rows'] as $row)
                <tr><td class="day">{{ $row['label'] }}</td>@foreach($row['cells'] as $cell)<td @if($cell !== null) style="background: {{ $cell[0] }}; color: {{ $cell[1] }}" @endif>{{ $cell[2] ?? '' }}</td>@endforeach</tr>
            @endforeach
        </table>
        @endif
    @elseif($section['kind'] === 'strip')
        <table class="heat">
            @foreach($data['rows'] as $row)
                <tr><td class="day" style="width: 110px">{{ $row['label'] }}</td>@foreach($row['cells'] as $cell)<td @if($cell !== null) style="background: {{ $cell[0] }}; color: {{ $cell[1] }}" @endif>{{ $cell[2] ?? '—' }}</td>@endforeach</tr>
            @endforeach
        </table>
        <table class="axis"><tr><td>{{ $data['from'] }}</td><td style="text-align: right">{{ $data['to'] }}</td></tr></table>
    @elseif($section['kind'] === 'table')
        <table class="grid">
            <thead><tr>@foreach($data['heads'] as $i => $head)<th @if($i > 0) class="n" @endif>{{ $head }}</th>@endforeach</tr></thead>
            <tbody>
            @foreach($data['rows'] as $row)
                <tr @if($row['total']) class="sum" @endif><td>{{ $row['label'] }}</td>@foreach($row['cells'] as $cell)<td class="n">{{ $cell['text'] }}@if($cell['delta'] !== null)<div class="d">{{ $cell['delta'] }}</div>@endif</td>@endforeach</tr>
            @endforeach
            </tbody>
        </table>
    @else
        <table class="grid">
            <thead><tr>@foreach($data['heads'] as $head)<th>{{ $head }}</th>@endforeach</tr></thead>
            <tbody>
            @foreach($data['rows'] as $row)
                <tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @if($section['note'] !== null)<p class="note">{{ $section['note'] }}</p>@endif
@endforeach

@if($content->skipped !== [])
    <div class="box">
        <b>{{ $words->say('file.left_out') }}</b>
        @foreach($content->skipped as $skipped)<p>{{ $skipped['title'] }}: {{ $skipped['text'] }}</p>@endforeach
    </div>
@endif

<h2>{{ $words->say('file.numbers') }}</h2>
<table class="grid">
    @foreach($content->numbers as $number)
        <tr><td class="mono" style="width: 26%">{{ $number['key'] }}<br>{{ $words->say('file.version', ['n' => $number['version']]) }}</td><td style="width: 24%">{{ $number['label'] }}</td><td>{{ $number['sentence'] }}</td></tr>
    @endforeach
</table>
</body>
</html>
