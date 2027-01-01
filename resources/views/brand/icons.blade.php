@if ($look['favicon'] !== null)
@foreach ([16, 32, 48] as $size)
        <link rel="icon" type="image/png" sizes="{{ $size }}x{{ $size }}" href="{{ App\Domain\Branding\Assets\BrandAssets::address($look['favicon'], (string) $size) }}" />
@endforeach
        <link rel="apple-touch-icon" sizes="180x180" href="{{ App\Domain\Branding\Assets\BrandAssets::address($look['favicon'], '180') }}" />
@else
        <link rel="icon" href="/favicon.ico" />
@endif
