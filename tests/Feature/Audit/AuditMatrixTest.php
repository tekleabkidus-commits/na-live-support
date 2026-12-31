<?php

declare(strict_types=1);

require_once __DIR__.'/AuditSupport.php';

/*
| Doc 17 FR-03, NFR-06, T-08, AC-01: the matrix and the gate that keeps it true. The gate must
| fail for each promise it makes, or it promises nothing.
*/

/** Run the gate on a copy of what it reads, with one thing changed. */
function gateWith(string $file, Closure $change): array
{
    $root = sys_get_temp_dir().'/audit-gate-'.getmypid();
    if (! is_dir($root)) {
        mkdir($root);
        foreach (['app', 'ci', 'lang', 'registries', 'tests'] as $dir) {
            exec('cp -r '.escapeshellarg(base_path($dir)).' '.escapeshellarg($root.'/'.$dir));
        }
    }
    $original = (string) file_get_contents($root.'/'.$file);
    $changed = $change($original);
    expect($changed)->not->toBe($original);
    file_put_contents($root.'/'.$file, $changed);
    exec(PHP_BINARY.' '.escapeshellarg($root.'/ci/audit-matrix.php').' 2>&1', $said, $code);
    file_put_contents($root.'/'.$file, $original);

    return [$code, implode("\n", $said)];
}

afterAll(static function (): void {
    exec('rm -rf '.escapeshellarg(sys_get_temp_dir().'/audit-gate-'.getmypid()));
});

it('AC-01/NFR-06: every registered action has a class, two phrases, a place that writes it and a test that wrote it', function (): void {
    exec(PHP_BINARY.' '.escapeshellarg(base_path('ci/audit-matrix.php')).' 2>&1', $said, $code);
    expect($code)->toBe(0, implode("\n", $said));
});

it('T-08: the gate fails when an action loses its class, its phrase, its test, or its writer, and when a new permission has no line', function (string $file, string $find, string $put, string $says): void {
    [$code, $said] = gateWith($file, static fn (string $s): string => (string) preg_replace($find, $put, $s, 1));
    expect($code)->toBe(1)->and($said)->toContain($says);
})->with([
    'an action without a class' => ['registries/audit-matrix.php', "/'customer\\.blocked',/", '', 'customer.blocked: no class'],
    'a phrase that is missing in Amharic' => ['lang/am/audit_actions.php', "/\\s+'customer\\.blocked' => '[^']*',/", '', 'customer.blocked: no phrase in lang/am'],
    'a test that no longer writes it' => ['tests/Support/audit-emissions.php', "/\\s+'customer\\.blocked' => '[^']*',/", '', 'customer.blocked: no test writes it'],
    'an action nobody registered' => ['app/Domain/Audit/Holds/HoldService.php', "/->record\\('audit\\.hold\\.created'/", "->record('audit.hold.invented'", 'audit.hold.invented: written in app/, but not registered'],
    'a high-risk permission without a line' => ['registries/audit-matrix.php', "/\\s+'customers\\.delete' => \\[[^\\]]*\\],/", '', 'customers.delete: a high-risk permission without a line'],
]);
