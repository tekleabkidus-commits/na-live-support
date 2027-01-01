<?php

declare(strict_types=1);

use App\Domain\Branding\Assets\SvgCleaner;
use App\Domain\Branding\Checks\ImageContrast;
use App\Domain\Conversations\Media\ScanVerdict;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/BrandingSupport.php';

/* Doc 16 FR-01, FR-04, EC-09, SEC-06: a picture is refused at the upload with the number that was wrong, or it is safe. */

const BRAND_SVG = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 400 100" onload="alert(1)">'
    .'<script>fetch("https://evil.example")</script><foreignObject><body xmlns="http://www.w3.org/1999/xhtml"><iframe src="https://evil.example"/></body></foreignObject>'
    .'<defs><linearGradient id="g"><stop offset="0" stop-color="#0a7a5a"/></linearGradient></defs>'
    .'<image href="https://evil.example/pixel.png"/><use xlink:href="https://evil.example/x.svg#a"/><a href="javascript:alert(2)"><rect width="400" height="100" fill="url(#g)" onclick="x()"/></a>'
    .'<path d="M0 0" style="background:url(https://evil.example/y)"/></svg>';

it('takes everything out of a drawing that could run or call home, says so, and keeps the drawing', function (): void {
    $clean = (new SvgCleaner)->clean(BRAND_SVG);
    expect($clean['svg'])->not->toContain('script')->not->toContain('evil.example')->not->toContain('foreignObject')->not->toContain('onload')->not->toContain('onclick')->not->toContain('javascript')
        ->and($clean['svg'])->toContain('linearGradient')->toContain('url(#g)')
        ->and($clean['stripped'])->toContain('<script>')->and([$clean['width'], $clean['height']])->toBe([400, 100]);
});

it('refuses a drawing that defines entities, and what is no drawing', function (string $source): void {
    $clean = (new SvgCleaner)->clean($source);
    expect($clean === null || (! str_contains($clean['svg'], 'root:') && ! str_contains($clean['svg'], 'ENTITY')))->toBeTrue();
})->with([
    '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>',
    '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY a "aaaaaaaa"><!ENTITY b "&a;&a;&a;&a;">]><svg xmlns="http://www.w3.org/2000/svg"><text>&b;</text></svg>',
    '<html><body>no</body></html>', '', 'not xml at all <svg',
]);

it('stores the cleaned drawing, with its story in the log', function (): void {
    [, $admin] = brandScene();
    $asset = brandUpload($admin, 'logo_light', 'mark.svg', BRAND_SVG)->assertCreated()->json('asset');
    expect($asset['stripped'])->toContain('<script>')->and($asset['width'])->toBe(400);
    $stored = Storage::disk(brandDisk())->get(DB::table('brand_assets')->value('storage_path'));
    expect($stored)->not->toContain('script')->and(auditPayloads('branding.asset_uploaded')[0]['kind'])->toBe('logo_light');

    // Its public address answers a stranger, and what it answers can do nothing.
    $answer = $this->get('https://localhost'.$asset['url'])->assertOk();
    expect($answer->headers->get('Content-Type'))->toContain('image/svg+xml')->and($answer->headers->get('Content-Security-Policy'))->toContain('sandbox')
        ->and($answer->headers->get('Cache-Control'))->toContain('immutable')->and($answer->headers->getCookies())->toBe([]);
    $this->get('https://localhost/brand/'.Illuminate\Support\Str::uuid7())->assertNotFound();
});

it('refuses with the number that was wrong', function (string $kind, string $name, Closure $bytes, string $code, string $says): void {
    [, $admin] = brandScene();
    $answer = brandUpload($admin, $kind, $name, $bytes())->assertStatus(422)->assertJsonPath('refusal_code', $code);
    expect($answer->json('detail'))->toContain($says)->and(DB::table('brand_assets')->count())->toBe(0);
})->with([
    'too heavy' => ['logo_light', 'hero.png', static fn (): string => brandPng(300, 100).str_repeat("\0", 1_800_000), 'asset_size', '512 KB'],
    'a document' => ['logo_light', 'guide.svg', static fn (): string => '%PDF-1.7 not a picture', 'asset_type_logo', 'guide.svg'],
    'a photo as a logo' => ['logo_dark', 'x.png', static fn (): string => "\xFF\xD8\xFF\xE0 jpeg", 'asset_type_logo', 'SVG'],
    'an icon that is not square' => ['favicon', 'i.png', static fn (): string => brandPng(300, 200), 'asset_not_square', '300 × 200'],
    'an icon that is too small' => ['favicon', 'i.png', static fn (): string => brandPng(64, 64), 'asset_too_small', '180'],
    'a drawing as an icon' => ['favicon', 'i.svg', static fn (): string => BRAND_SVG, 'asset_type_favicon', 'PNG'],
    'broken' => ['login_background', 'b.png', static fn (): string => "\x89PNG\r\n\x1a\nnothing", 'asset_unreadable', 'b.png'],
    'empty' => ['logo_light', 'e.png', static fn (): string => '', 'asset_unreadable', 'e.png'],
]);

it('stores nothing the virus check did not pass, and nothing while the check is away', function (ScanVerdict $verdict, int $status, string $code): void {
    [, $admin] = brandScene();
    brandScanner($verdict);
    brandUpload($admin, 'logo_light', 'mark.png', brandPng(400, 100))->assertStatus($status)->assertJsonPath('refusal_code', $code);
    expect(DB::table('brand_assets')->count())->toBe(0)->and(Storage::disk(brandDisk())->allFiles())->toBe([]);
})->with([[ScanVerdict::Infected, 422, 'asset_infected'], [ScanVerdict::Unavailable, 503, 'asset_scanner_away']]);

it('makes every size of the browser icon from one square picture', function (): void {
    [, $admin] = brandScene();
    $url = brandUpload($admin, 'favicon', 'icon.png', brandPng(256, 256))->assertCreated()->json('asset.url');
    foreach ([16, 32, 48, 180] as $size) {
        $bytes = $this->get("https://localhost{$url}/{$size}")->assertOk()->getContent();
        expect(array_slice(getimagesizefromstring((string) $bytes) ?: [], 0, 2))->toBe([$size, $size]);
    }
    $this->get("https://localhost{$url}/64")->assertNotFound();
});

it('tells about a square logo and takes it', function (): void {
    [, $admin] = brandScene();
    $asset = brandUpload($admin, 'logo_light', 'square.png', brandPng(200, 200))->assertCreated()->json('asset');
    expect($asset['warning'])->toContain('1:1');
    $report = brandSave($admin, ['logo_light' => $asset['id']])->assertOk()->json('report');
    expect($report['failures'])->toBe([])->and(array_column($report['warnings'], 'field'))->toContain('logo_light');
    brandPublish($admin)->assertOk();
});

it('takes pixels for a drawing only as a real picture, and only of its own', function (): void {
    [, $admin] = brandScene();
    $id = brandUpload($admin, 'logo_light', 'mark.svg', BRAND_SVG)->assertCreated()->json('asset.id');
    $send = function (string $id, string $bytes) use ($admin): Illuminate\Testing\TestResponse {
        $answer = $this->actingAs($admin, 'staff')->post("https://localhost/admin/settings/branding/pictures/{$id}/pixels", ['file' => UploadedFile::fake()->createWithContent('logo.png', $bytes)], ['Accept' => 'application/json']);
        bindTenant($GLOBALS['__settings_tenant']);

        return $answer;
    };
    $send($id, '<svg onload="x()"/>')->assertOk()->assertJsonPath('taken', false);
    $send($id, brandPng(480, 120))->assertOk()->assertJsonPath('taken', true);
    expect(collect(auditPayloads('branding.asset_uploaded'))->last())->toMatchArray(['kind' => 'pixels']);
    // What a public address answers never changes: they are taken once.
    $before = $this->get("https://localhost/brand/{$id}/png")->getContent();
    bindTenant($GLOBALS['__settings_tenant']);
    $send($id, brandPng(480, 120, [200, 0, 0]))->assertOk()->assertJsonPath('taken', false);
    expect($this->get("https://localhost/brand/{$id}/png")->getContent())->toBe($before);
    bindTenant($GLOBALS['__settings_tenant']);

    // A look that is published without them keeps showing its name in emails.
    $bare = brandUpload($admin, 'logo_light', 'bare.svg', BRAND_SVG)->assertCreated()->json('asset.id');
    brandSave($admin, ['logo_light' => $bare])->assertOk();
    brandPublish($admin)->assertOk();
    $send($bare, brandPng(480, 120))->assertOk()->assertJsonPath('taken', false);
    $send((string) Illuminate\Support\Str::uuid7(), brandPng(480, 120))->assertNotFound();
    $this->get("https://localhost/brand/{$id}/png")->assertOk()->assertHeader('Content-Type', 'image/png');
});

it('measures the picture where the texts stand and offers the lightest cover that is enough', function (): void {
    [, $admin] = brandScene();
    $bright = brandUpload($admin, 'login_background', 'sky.png', brandPng(1600, 900, [230, 235, 240]))->assertCreated()->json('asset.id');
    $report = brandSave($admin, ['login.background' => 'image', 'login.image' => $bright])->assertOk()->json('report');
    $finding = collect($report['failures'])->firstWhere('field', 'login.scrim');
    expect($report['regions'])->toHaveCount(4)->and($finding['fix']['path'])->toBe('login.scrim')->and($finding['fix']['value'])->toBeGreaterThanOrEqual(40);
    brandSave($admin, ['login.scrim' => $finding['fix']['value']])->assertJsonPath('report.failures', []);
    brandSave($admin, ['login.scrim' => $finding['fix']['value'] - 10]);
    expect(brandSave($admin, ['login.scrim' => max(0, $finding['fix']['value'] - 20)])->json('report.failures'))->not->toBe([]);

    // One bright corner under the footer is enough to fail: a line is as readable as its worst word.
    $image = imagecreatetruecolor(1440, 900);
    imagefilledrectangle($image, 300, 850, 420, 899, (int) imagecolorallocate($image, 255, 255, 255));
    $regions = collect(app(ImageContrast::class)->regions($image, 0))->keyBy(static fn (array $r): string => $r['key'].$r['screen']);
    expect($regions['footcomputer']['passes'])->toBeFalse()->and($regions['languagescomputer']['passes'])->toBeTrue();
});

it('keeps the pictures of one company out of the look of another', function (): void {
    [, $admin] = brandScene();
    $mine = brandUpload($admin, 'logo_light', 'mark.png', brandPng(400, 100))->assertCreated()->json('asset.id');
    [, $other] = brandScene();
    brandSave($other, ['logo_light' => $mine])->assertStatus(422)->assertJsonPath('refusal_code', 'field');
    // A favicon is no logo either.
    $icon = brandUpload($other, 'favicon', 'icon.png', brandPng(256, 256))->json('asset.id');
    brandSave($other, ['logo_dark' => $icon])->assertStatus(422);
});
