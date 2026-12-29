<?php

declare(strict_types=1);

use App\Support\BuildId;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Doc 07 FR-30 — the build id follows the built page files, and every answer an open inbox asks for carries it.
 */
beforeEach(function (): void {
    // A public folder of its own, with a copy of the built manifest: the real one is never touched.
    $this->publicFolder = storage_path('framework/testing/build-id-'.Str::uuid7());
    File::ensureDirectoryExists($this->publicFolder.'/build');
    File::copy(public_path('build/manifest.json'), $this->publicFolder.'/build/manifest.json');
    app()->usePublicPath($this->publicFolder);
    config(['app.build_id' => null]);
});

afterEach(function (): void {
    File::deleteDirectory($this->publicFolder);
});

it('changes exactly when the built page files change', function (): void {
    $manifest = $this->publicFolder.'/build/manifest.json';
    $before = app(BuildId::class)->current();

    expect($before)->not->toBe('dev')->not->toBe('')
        ->and(app(BuildId::class)->current())->toBe($before);

    // The same worker, without a restart (Octane): the id is read, not remembered.
    File::append($manifest, "\n");
    expect(app(BuildId::class)->current())->not->toBe($before)->not->toBe('dev');
});

it('takes APP_BUILD_ID when it is set, and says "dev" when nothing was built', function (): void {
    config(['app.build_id' => 'fixture-build']);
    expect(app(BuildId::class)->current())->toBe('fixture-build');

    File::delete($this->publicFolder.'/build/manifest.json');
    foreach ([null, ''] as $unset) {
        config(['app.build_id' => $unset]);
        expect(app(BuildId::class)->current())->toBe('dev');
    }
});

it('gives the page, the sync and both status answers the same id', function (): void {
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $viewer = inboxScopedActor('All', 'Fixture Build Id Role');
    $ask = fn (string $method, string $path) => $this->actingAs($viewer, 'staff')
        ->json($method, 'https://localhost/inbox/'.$path)->assertOk()->json('build_id');

    $page = $this->actingAs($viewer, 'staff')->get('https://localhost/inbox')->assertOk()->viewData('page')['props']['buildId'];
    expect($page)->not->toBe('dev')
        ->and($ask('GET', 'sync'))->toBe($page)
        ->and($ask('GET', 'status'))->toBe($page)
        ->and($ask('POST', 'status/heartbeat'))->toBe($page);

    File::append($this->publicFolder.'/build/manifest.json', "\n");
    $now = $ask('GET', 'sync');
    expect($now)->not->toBe($page)
        ->and($ask('GET', 'status'))->toBe($now)
        ->and($ask('POST', 'status/heartbeat'))->toBe($now);
});
