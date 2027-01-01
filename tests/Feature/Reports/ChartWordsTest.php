<?php

declare(strict_types=1);

use App\Domain\Reports\Registry\Dimensions;

/*
 * Doc 15 §9, §14 — the words of the charts. The pages get them as one flat list, so a key that is missing in one language
 * would be an empty place on the screen that nobody sees but its reader.
 */

/** @return array<string, string> */
function chartWords(string $language): array
{
    /** @var array<string, string> $words */
    $words = require lang_path($language.'/reports_charts.php');

    return $words;
}

it('has every chart string in both languages, with the same places to fill in', function (): void {
    $en = chartWords('en');
    $am = chartWords('am');

    expect(array_keys($am))->toBe(array_keys($en));
    foreach ($en as $key => $text) {
        preg_match_all('/:[a-z_]+/', $text, $wanted);
        preg_match_all('/:[a-z_]+/', $am[$key], $given);
        expect(collect($given[0])->unique()->sort()->values()->all())->toBe(collect($wanted[0])->unique()->sort()->values()->all(), $key);
        expect(trim($am[$key]))->not->toBe('', $key);
    }
});

it('names every dimension of the registry, for one of it and for many', function (): void {
    foreach (['en', 'am'] as $language) {
        $words = chartWords($language);
        foreach ([...array_keys(Dimensions::COLUMNS), ...array_keys(Dimensions::FAMILY)] as $dimension) {
            expect($words)->toHaveKeys(['dim_'.$dimension, 'dims_'.$dimension]);
        }
    }
});

it('uses in the components only strings that exist', function (): void {
    $words = chartWords('en');
    $files = [
        ...(glob(resource_path('js/Components/Reports/charts/*')) ?: []),
        resource_path('js/Components/Reports/ReportPanel.vue'),
        resource_path('js/Components/Reports/FormulaButton.vue'),
        resource_path('js/Components/Reports/format.ts'),
    ];
    $used = [];
    foreach ($files as $file) {
        preg_match_all('/\b(?:copy|props\.copy|c)\.([a-z][a-z0-9_]+)\b/', (string) file_get_contents($file), $found);
        $used = [...$used, ...$found[1]];
    }

    expect($used)->not->toBeEmpty()
        ->and(array_values(array_diff(array_unique($used), array_keys($words))))->toBe([]);
});
