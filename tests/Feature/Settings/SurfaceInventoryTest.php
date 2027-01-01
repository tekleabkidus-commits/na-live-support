<?php

declare(strict_types=1);

use App\Http\Middleware\SpeakTestLanguage;
use App\Support\I18n\TestLanguage;
use Symfony\Component\Finder\Finder;

require_once __DIR__.'/SettingsSupport.php';

/* Doc 16 FR-05, T-08, AC-01: the sweep sees every page, and its made-up language reaches nobody. */

it('every page of the platform is in the list of the sweep, or says why it is not', function (): void {
    $drawn = [];
    foreach (Finder::create()->files()->in([base_path('app'), base_path('routes')])->name('*.php') as $file) {
        preg_match_all("/render\\(\\s*(?:[^,()]*\\?\\s*)?'([A-Z][A-Za-z]+\\/[A-Za-z\\/]+)'/", $file->getContents(), $found);
        $drawn = [...$drawn, ...$found[1]];
    }
    $list = json_decode((string) file_get_contents(base_path('tests/Browser/support/surfaces.json')), true, 8, JSON_THROW_ON_ERROR);
    $known = [...array_keys($list['pages']), ...array_keys($list['elsewhere'])];
    // And from the other side: a controller may hand the page's name on, so every file counts too.
    foreach (Finder::create()->files()->in(resource_path('js/Pages'))->name('*.vue') as $file) {
        $drawn[] = str_replace('\\', '/', substr($file->getRelativePathname(), 0, -4));
    }
    expect(array_values(array_diff(array_unique($drawn), $known)))->toBe([])
        ->and(array_values(array_filter($known, static fn (string $page): bool => ! is_file(resource_path("js/Pages/{$page}.vue")))))->toBe([]);
});

it('every address the sweep opens belongs to a page', function (): void {
    $list = json_decode((string) file_get_contents(base_path('tests/Browser/support/surfaces.json')), true, 8, JSON_THROW_ON_ERROR);
    $lost = array_filter(array_column($list['pages'], 'path'), static function (string $path): bool {
        try {
            app('router')->getRoutes()->match(Illuminate\Http\Request::create('https://localhost'.str_replace('{id}', '01900000-0000-7000-8000-000000000001', $path)));

            return false;
        } catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            return true;
        }
    });
    expect(array_values($lost))->toBe([]);
});

it('the made-up language leaves alone what is filled in later, plural ranges and tags', function (): void {
    expect(TestLanguage::say('Hello :name'))->toBe('⟦Hëllö :name łöñg⟧')
        ->and(TestLanguage::say('{0} None|[2,*] :count bots'))->toStartWith('{0} ⟦')->toContain('|[2,*] ⟦:count bötš')
        ->and(TestLanguage::say('Read <b>this</b> now'))->toContain('<b>', '</b>')
        ->and(TestLanguage::say(['a' => ':count', 'b' => 'https://example.org/x', 'c' => '·']))->toBe(['a' => ':count', 'b' => 'https://example.org/x', 'c' => '·']);
});

it('a live or staging system does not know it, a test system speaks it for one request only', function (): void {
    $ask = static fn (): string => (string) test()->get('https://localhost/login', [SpeakTestLanguage::HEADER => '1'])->assertOk()->getContent();
    $mark = trim((string) json_encode(TestLanguage::OPEN), '"');
    expect($ask())->toContain($mark)->and((string) test()->get('https://localhost/login')->getContent())->not->toContain($mark);
    foreach (['production', 'staging'] as $environment) {
        app()->detectEnvironment(static fn (): string => $environment);
        expect($ask())->not->toContain($mark);
    }
    app()->detectEnvironment(static fn (): string => 'testing');
});
