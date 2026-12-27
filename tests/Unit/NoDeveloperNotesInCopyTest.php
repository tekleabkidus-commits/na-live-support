<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Copy is written for the person reading the screen
|--------------------------------------------------------------------------
|
| "Departments arrive with Doc 11" told an agent about our build plan. Nothing an agent
| or a customer reads may name a specification document, a requirement id, a build step or
| a screen number, in English or in Amharic.
|
| NOT YET COVERED, on the record: the ADMIN screens below still carry such codes in their
| help text ("(BR-05)"). They are listed by name so that nothing joins them silently; the
| list may only shrink. BUILD-STATUS carries the clean-up as after-launch work.
|
*/

const ADMIN_COPY_WITH_SPEC_CODES = ['ai.backoffice.', 'kb.manager.', 'workflow.ui.', 'sms.screens.', 'sms.refused.'];

/** @return array<string, string> dotted key → text */
function flatCopy(string $locale): array
{
    $flat = [];
    $walk = function (array $lines, string $prefix) use (&$walk, &$flat): void {
        foreach ($lines as $key => $line) {
            is_array($line) ? $walk($line, $prefix.$key.'.') : $flat[$prefix.$key] = (string) $line;
        }
    };
    foreach (glob(dirname(__DIR__, 2)."/lang/{$locale}/*.php") ?: [] as $file) {
        $walk(require $file, basename($file, '.php').'.');
    }

    return $flat;
}

function namesTheBuildPlan(string $line): bool
{
    return preg_match(
        '/\bDocs? ?\d{1,2}\b|ሰነድ ?\d{1,2}|\b(?:FR|NFR|AC|BR|EC|SEC|FS|SS)-\d+|\bB\d{1,2}-[AS]\d{2}|\bADR\b|\barrives? (?:with|later)\b|ጋር ይመጣ/u',
        $line,
    ) === 1;
}

it('no agent or customer copy names a document, a requirement or the build plan', function (string $locale): void {
    $copy = flatCopy($locale);
    expect(count($copy))->toBeGreaterThan(1000);

    $notes = array_filter(
        $copy,
        static fn (string $line, string $key): bool => namesTheBuildPlan($line)
            && array_filter(ADMIN_COPY_WITH_SPEC_CODES, static fn (string $prefix): bool => str_starts_with($key, $prefix)) === [],
        ARRAY_FILTER_USE_BOTH,
    );

    expect($notes)->toBe([]);
})->with(['en', 'am']);

it('the check recognizes the notes that were really there', function (string $note): void {
    expect(namesTheBuildPlan($note))->toBeTrue();
})->with([
    'Departments arrive with Doc 11 — routing will name the queue here.',
    'ክፍሎች ከሰነድ 11 ጋር ይመጣሉ — መስመር አመራሩ ወረፋውን እዚህ ይሰይማል።',
    'Team sharing arrives with the org directory',
    'Presence is platform law (BR-05).',
]);
