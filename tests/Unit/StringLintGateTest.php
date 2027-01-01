<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/*
| Doc 16 SS-02, AC-01, Doc 01 FR-09: the gate is shown a page with a word in it. It says the file and
| the line somebody has to open, and lets the same page pass when the word is a key.
*/

/** @return array{0: int, 1: string} */
function lintOf(string $vue, string $blade): array
{
    $root = sys_get_temp_dir().'/lint-'.bin2hex(random_bytes(6));
    foreach (['ci', 'resources/js/Pages', 'resources/views'] as $folder) {
        mkdir($root.'/'.$folder, recursive: true);
    }
    copy(dirname(__DIR__, 2).'/ci/string-lint.php', $root.'/ci/string-lint.php');
    file_put_contents($root.'/ci/string-lint-allowlist.php', '<?php return [];');
    file_put_contents($root.'/resources/js/Pages/Seeded.vue', $vue);
    file_put_contents($root.'/resources/views/seeded.blade.php', $blade);
    $run = new Process([PHP_BINARY, $root.'/ci/string-lint.php']);
    $run->run();
    (new Illuminate\Filesystem\Filesystem)->deleteDirectory($root);

    return [(int) $run->getExitCode(), $run->getOutput().$run->getErrorOutput()];
}

it('stops a build with a word in a template, and names the file and the line', function (): void {
    [$code, $said] = lintOf(
        "<script setup lang=\"ts\">\nconst t = (k: string) => k;\n</script>\n\n<template>\n    <form>\n        <button>\n            Submit\n        </button>\n        <input placeholder=\"Your name\" />\n    </form>\n</template>\n",
        "{{-- a comment\n     over two lines --}}\n@if (strlen(\$a) > 1)\n    <p>Hello there</p>\n@endif\n",
    );
    expect($code)->toBe(1)
        ->and($said)->toContain('resources/js/Pages/Seeded.vue:8: hardcoded text node "Submit"')
        ->toContain('resources/js/Pages/Seeded.vue:10: hardcoded placeholder attribute "Your name"')
        ->toContain('resources/views/seeded.blade.php:4: hardcoded text node "Hello there"');
});

it('lets the same page pass when its words are keys', function (): void {
    [$code] = lintOf("<template>\n    <button :title=\"t('x')\">{{ t('form.submit') }}</button>\n</template>\n", "<p>{{ __('form.hello') }}</p>\n");
    expect($code)->toBe(0);
});
