<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| A "must not contain" check names one thing (CLAUDE.md §0.3)
|--------------------------------------------------------------------------
|
| Pest reads every argument of toContain() as a thing to look for: the second
| one is no message. After `->not` the check is green as soon as ONE of them is
| missing — with a sentence as the second argument it can never turn red. So:
| one argument after `->not`, and the sentence in a comment above it.
|
*/

/** @return list<int> the lines where a negated toContain() has more than one argument */
function negatedContainsWithMore(string $source): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $t): bool => ! $t->isIgnorable()));
    $lines = [];
    foreach ($tokens as $i => $token) {
        if ($token->text !== 'not' || ! in_array($tokens[$i + 2]->text ?? '', ['toContain', 'toContainEqual'], true) || ($tokens[$i + 3]->text ?? '') !== '(') {
            continue;
        }
        $depth = 0;
        for ($j = $i + 4; isset($tokens[$j]); $j++) {
            $text = $tokens[$j]->text;
            if ($depth === 0 && $text === ')') {
                break;
            }
            if ($depth === 0 && ($text === '...' || ($text === ',' && ($tokens[$j + 1]->text ?? '') !== ')'))) {
                $lines[] = $token->line;
                break;
            }
            $depth += match (true) {
                in_array($text, ['(', '[', '{'], true) || $tokens[$j]->is(T_CURLY_OPEN) => 1,
                in_array($text, [')', ']', '}'], true) => -1,
                default => 0,
            };
        }
    }

    return $lines;
}

it('finds the shape, and only the shape', function (string $code, array $lines): void {
    expect(negatedContainsWithMore("<?php\n".$code))->toBe($lines);
})->with([
    'a message' => ["expect(\$a)->not->toContain('x', 'must not');", [2]],
    'over two lines' => ["expect(\$a)->not->toContain('x',\n 'must not');", [2]],
    'a call as the first' => ["expect(\$a)->not->toContain(\$b->id(1, 2), 'must not');", [2]],
    'a list spread out' => ['expect($a)->not->toContain(...$b);', [2]],
    'one thing' => ["expect(\$a)->not->toContain('x, y');", []],
    'one thing, comma at the end' => ["expect(\$a)->not->toContain(\n 'x',\n);", []],
    'one call' => ['expect($a)->not->toContain(f([1, 2], "{$c}"));', []],
    'not negated' => ["expect(\$a)->toContain('x', 'y');", []],
    'a comment' => ["// ->not->toContain('x', 'y')", []],
]);

it('no test looks for more than one thing in a "must not contain" check', function (): void {
    $found = [];
    $seen = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS)) as $file) {
        assert($file instanceof SplFileInfo);
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $seen++;
        foreach (negatedContainsWithMore((string) file_get_contents($file->getPathname())) as $line) {
            $found[] = str_replace(dirname(__DIR__, 2).'/', '', $file->getPathname()).':'.$line;
        }
    }

    expect($seen)->toBeGreaterThan(400)->and($found)->toBe([]);
});
