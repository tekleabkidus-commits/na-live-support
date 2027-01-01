<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| audit-matrix gate (Doc 17 FR-03, NFR-06, T-02, T-08, AC-01, AC-10)
|------------------------------------------------------------------------------
|
| "No auditable action ships unaudited", as a check that a machine can make:
|
|   1. registries/audit-coverage.php and registries/audit-matrix.php name the same actions.
|   2. Every action has a phrase in lang/en and lang/am.
|   3. Every action is written somewhere in app/ (a registered action that nothing writes is a
|      promise nobody keeps).
|   4. A test really wrote it (tests/Support/audit-emissions.php), or it is exempt with a reason.
|   5. Every high-risk permission, settings group and notification has a line in the matrix.
|   6. Every `->record('…')` in app/ names a registered action.
|
| php ci/audit-matrix.php                      check
| php ci/audit-matrix.php --ledger=<folder>    rewrite tests/Support/audit-emissions.php from what a run
|                                              of the whole suite with AUDIT_LEDGER=<folder> wrote
| php ci/audit-matrix.php --proven=<folder>    stop when the run that just ended did not write every
|                                              action; CI asks this after the whole suite
|
*/

$root = dirname(__DIR__);
/** @var list<array{action_key: string}> $coverage */
$coverage = require $root.'/registries/audit-coverage.php';
/** @var array{high: list<string>, standard: list<string>, absent: list<string>, identity: array<string, mixed>, raise: array<string, mixed>, permissions: array<string, list<string>>, settings: array<string, string>, notifications: array<string, string>, exempt: array<string, string>} $matrix */
$matrix = require $root.'/registries/audit-matrix.php';
$keys = array_column($coverage, 'action_key');
$emissionsFile = $root.'/tests/Support/audit-emissions.php';

if (preg_match('/^--(ledger|proven)=(.+)$/', $argv[1] ?? '', $m) === 1) {
    $written = [];
    foreach (glob($m[2].'/*.tsv') ?: [] as $file) {
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$key, $test] = explode("\t", $line) + [1 => ''];
            if (in_array($key, $keys, true) && (! isset($written[$key]) || strcmp($test, $written[$key]) < 0)) {
                $written[$key] = $test;
            }
        }
    }
    if ($m[1] === 'proven') {
        $missing = array_diff($keys, array_keys($written), array_keys($matrix['exempt']));
        if ($missing !== []) {
            fwrite(STDERR, 'audit-matrix: FAIL — no test of this run wrote: '.implode(', ', $missing)."\n");
            exit(1);
        }
        echo sprintf("audit-matrix: PASS (this run wrote %d of %d actions, %d are exempt)\n", count($written), count($keys), count($matrix['exempt']));
        exit(0);
    }
    ksort($written);
    $rows = '';
    foreach ($written as $key => $test) {
        $rows .= "    '{$key}' => '{$test}',\n";
    }
    file_put_contents($emissionsFile, "<?php\n\ndeclare(strict_types=1);\n\n// Which test writes which audit action (Doc 17 FR-03a, US-07). Made by ci/audit-matrix.php from a run\n// of the whole suite; the test named is the first one in the alphabet.\n\nreturn [\n{$rows}];\n");
    echo 'audit-matrix: wrote '.count($written).' of '.count($keys)." actions\n";
}

$problems = [];
$classes = array_merge($matrix['high'], $matrix['standard']);
foreach (array_diff($keys, $classes) as $key) {
    $problems[] = "{$key}: no class in registries/audit-matrix.php (high or standard)";
}
foreach (array_diff($classes, $keys) as $key) {
    $problems[] = "{$key}: in audit-matrix.php, but not in audit-coverage.php";
}
foreach (array_keys(array_filter(array_count_values($classes), static fn (int $n): bool => $n > 1)) as $key) {
    $problems[] = "{$key}: has two classes";
}
foreach ([...$matrix['absent'], ...array_keys($matrix['identity']), ...array_keys($matrix['raise']), ...array_keys($matrix['exempt'])] as $key) {
    if (! in_array($key, $keys, true)) {
        $problems[] = "{$key}: named in audit-matrix.php, but not an action";
    }
}

foreach (['en', 'am'] as $language) {
    /** @var array<string, string> $phrases */
    $phrases = require $root."/lang/{$language}/audit_actions.php";
    foreach ($keys as $key) {
        if (trim($phrases[$key] ?? '') === '') {
            $problems[] = "{$key}: no phrase in lang/{$language}/audit_actions.php";
        }
    }
    foreach (array_diff(array_keys($phrases), $keys) as $key) {
        $problems[] = "{$key}: a phrase in lang/{$language}, but not an action";
    }
}

$code = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
        $code .= file_get_contents($file->getPathname())."\n";
    }
}
foreach ($keys as $key) {
    if (isset($matrix['exempt'][$key]) || str_contains($code, "'{$key}'")) {
        continue;
    }
    // Some services build the key from a fixed beginning: 'sms.template.'.$event. Only the last part
    // may be built, or a beginning like 'sms.' would vouch for keys that nothing writes.
    $beginning = substr($key, 0, (int) strrpos($key, '.') + 1);
    $built = substr_count($beginning, '.') >= 2 && (str_contains($code, "'".$beginning."'") || preg_match("/[\"']".preg_quote($beginning, '/').'[{$%]/', $code) === 1);
    if (! $built) {
        $problems[] = "{$key}: registered, but nothing in app/ writes it";
    }
}
preg_match_all("/->record\(\s*(?:actionKey:\s*)?'([a-z0-9_.]+)'\s*,/", $code, $literal);
foreach (array_diff(array_unique($literal[1]), $keys) as $key) {
    // A recorder of something else (a metric, a step) has no dotted key.
    if (str_contains($key, '.')) {
        $problems[] = "{$key}: written in app/, but not registered";
    }
}

/** @var array<string, string> $emissions */
$emissions = is_file($emissionsFile) ? require $emissionsFile : [];
foreach ($keys as $key) {
    if (isset($matrix['exempt'][$key])) {
        continue;
    }
    if (! isset($emissions[$key])) {
        $problems[] = "{$key}: no test writes it (tests/Support/audit-emissions.php)";
    } elseif (! is_file($root.'/'.$emissions[$key])) {
        $problems[] = "{$key}: the test that writes it is gone ({$emissions[$key]})";
    }
}

/** @var list<array{key: string, risk?: string}> $permissions */
$permissions = require $root.'/registries/permissions.php';
foreach ($permissions as $permission) {
    if (($permission['risk'] ?? '') === 'high' && ! isset($matrix['permissions'][$permission['key']])) {
        $problems[] = "{$permission['key']}: a high-risk permission without a line in audit-matrix.php";
    }
}
/** @var list<array{key: string}> $settings */
$settings = require $root.'/registries/settings.php';
foreach (array_unique(array_map(static fn (array $s): string => explode('.', $s['key'])[0], $settings)) as $group) {
    if (! isset($matrix['settings'][$group])) {
        $problems[] = "{$group}.*: a settings group without a class in audit-matrix.php";
    }
}
/** @var list<array{category_key: string}> $notifications */
$notifications = require $root.'/registries/notifications.php';
foreach (array_column($notifications, 'category_key') as $category) {
    if (! isset($matrix['notifications'][$category])) {
        $problems[] = "{$category}: a notification without a line in audit-matrix.php";
    }
}
foreach ([...array_merge(...array_values($matrix['permissions'])), ...array_filter($matrix['notifications'], static fn (string $n): bool => ! str_starts_with($n, 'none: '))] as $key) {
    if (! in_array($key, $keys, true)) {
        $problems[] = "{$key}: tied to a permission or notification, but not an action";
    }
}

if ($problems !== []) {
    fwrite(STDERR, 'audit-matrix: FAIL — '.count($problems)." problem(s):\n");
    foreach ($problems as $problem) {
        fwrite(STDERR, "  - {$problem}\n");
    }
    exit(1);
}
foreach ($matrix['exempt'] as $key => $reason) {
    echo "  exempt: {$key} — {$reason}\n";
}
echo sprintf("audit-matrix: PASS (%d actions, %d high, %d exempt)\n", count($keys), count($matrix['high']), count($matrix['exempt']));
