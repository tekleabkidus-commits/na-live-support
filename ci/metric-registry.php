<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| metric-registry gate (Doc 15 BR-01, T-01): one dictionary, no exceptions
|--------------------------------------------------------------------------
|
| A number on a page, a dashboard, a file, a wall or the API comes from MetricQuery, or it is a second truth. This is the
| grep half of BR-01; the other half is tests/Contract/Reports, which asks every surface for every number.
|
|   1. Only the layers that count may name the two tables the numbers stand in.
|   2. The layers that show may not ask the tables behind the numbers (tickets, chats, messages …) for a count of their own.
|   3. The layers that show may not work out a percentage, except for where a bar ends on the screen.
|
| Exit 0 = pass, 1 = a second truth, or the gate has gone blind.
|
*/

chdir(dirname(__DIR__));

const COUNTING = ['app/Domain/Reports/Store/', 'app/Domain/Reports/Sources/', 'app/Domain/Reports/Query/'];
const SHOWING = [
    'app/Domain/Reports/Pages', 'app/Domain/Reports/Dashboards', 'app/Domain/Reports/Exports', 'app/Domain/Reports/Schedules',
    'app/Http/Controllers/Reports', 'resources/js/Components/Reports', 'resources/js/Pages/Reports', 'resources/views/reports',
];
const STORED = '/\b(report_facts|reports_aggregates)\b/';
const TRUTH = '/\b(?:table\(\s*[\'"]|FROM\s+|JOIN\s+)(tickets|conversations|messages|events|sla_instances|sla_instance_stages|surveys|sms_messages|ai_decisions|widget_health_counters)\b/';
const SHARE = '/\*\s*100(?![\d.])|(?<![\d.])100\s*\*/';
/** The feed shows sentences the AI wrote about a day; it takes the text, never a count. */
const READS_TEXT = ['app/Domain/Reports/Pages/ReportFeed.php' => 'ai_decisions'];
const DRAWN = '/%`|\'width\'\s*=>/';

/** @return list<string> */
function filesIn(string $folder): array
{
    $files = [];
    /** @var SplFileInfo $file */
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (in_array($file->getExtension(), ['php', 'vue', 'ts'], true)) {
            $files[] = $file->getPathname();
        }
    }
    sort($files);

    return $files;
}

/** @return list<string> "line: text" of every line that matches and is not excused */
function hits(string $code, string $pattern, ?string $excuse = null): array
{
    $found = [];
    foreach (explode("\n", $code) as $i => $line) {
        if (preg_match($pattern, $line) === 1 && preg_match('#^\s*(//|\*|/\*)#', $line) !== 1 && ($excuse === null || preg_match($excuse, $line) !== 1)) {
            $found[] = ($i + 1).': '.trim($line);
        }
    }

    return $found;
}

// The gate must still see what it guards: the store itself, the truth behind it, and a percentage nobody excused.
$sees = hits((string) file_get_contents('app/Domain/Reports/Query/MetricQuery.php'), STORED) !== []
    && hits((string) file_get_contents('app/Domain/Reports/Live/FloorTruth.php'), TRUTH) !== []
    && hits('return $solved / $all * 100;', SHARE, DRAWN) !== [] && hits('width: `${share * 100}%`', SHARE, DRAWN) === [];
if (! $sees) {
    fwrite(STDERR, "metric-registry: FAIL — the gate no longer recognises the code it guards. Mend its patterns, not this message.\n");
    exit(1);
}

$faults = [];
$read = 0;
foreach ([...filesIn('app'), ...filesIn('resources'), ...filesIn('routes')] as $file) {
    $read++;
    $code = (string) file_get_contents($file);
    $counts = array_filter(COUNTING, static fn (string $layer): bool => str_starts_with($file, $layer)) !== [];
    foreach ($counts ? [] : hits($code, STORED) as $hit) {
        $faults[] = "{$file}:{$hit}\n      reads the stored numbers past MetricQuery";
    }
    if (array_filter(SHOWING, static fn (string $layer): bool => str_starts_with($file, $layer.'/')) === []) {
        continue;
    }
    $text = READS_TEXT[$file] ?? null;
    foreach (hits($code, TRUTH, $text === null ? null : '/\b'.$text.'\b/') as $hit) {
        $faults[] = "{$file}:{$hit}\n      counts for itself; register a metric and ask MetricQuery";
    }
    foreach (hits($code, SHARE, DRAWN) as $hit) {
        $faults[] = "{$file}:{$hit}\n      works out a percentage; a rate is a metric with two sides";
    }
}

if ($faults !== []) {
    fwrite(STDERR, implode("\n", $faults)."\nmetric-registry: FAIL (".count($faults).' place(s) with a formula of their own). Doc 15 BR-01: every surface resolves a number through the metric registry.'."\n");
    exit(1);
}

echo "metric-registry: PASS ({$read} files read; no surface has a formula of its own)\n";
