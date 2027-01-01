<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Tests\Support\GoldenScene;

/*
 * Doc 15 FR-07, FR-08: an ask that means nothing gets an answer that says so, in the same words as every other refusal.
 * None of these may reach the database, whose own refusal would be a broken page and an alarm.
 */

it('refuses what the database could not read, and never breaks on it (FR-07, FR-08)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $ask = ['metric' => 'tickets.created', 'preset' => 'custom', 'from' => $scene->week->world->day(0, ''), 'to' => $scene->week->world->day(6, '')];
        $open = static fn (string $path, array $query) => test()->actingAs($scene->boss, 'staff')->getJson("https://localhost/reports/data/{$path}?".http_build_query($query));

        $open('list', $ask)->assertOk();
        foreach ([
            'a tag with a null byte' => ['filters' => ['tag' => ["a\0b"]]],
            'a tag that is no text' => ['filters' => ['tag' => ["\xB1\x31"]]],
            'a moment that no clock shows' => ['filters' => ['moment' => ['2026-02-31T25:61:00Z']]],
            'a moment in no zone on earth' => ['filters' => ['moment' => ['2026-02-03T10:00:00+77:00']]],
            'the year zero' => ['from' => '0000-01-01', 'to' => '0000-02-01'],
        ] as $what => $nonsense) {
            expect($open('list', $nonsense + $ask)->status())->toBe(422, $what);
        }
        expect($open('choices/tag', ['q' => "a\0b"])->status())->toBe(422)
            ->and($open('choices/tag', ['q' => 'a'])->status())->toBe(200);
    });
});

it('begins again at the top when a cursor was made up (FR-08)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $ask = ['metric' => 'tickets.created', 'preset' => 'custom', 'from' => $scene->week->world->day(0, ''), 'to' => $scene->week->world->day(6, '')];
        $open = static fn (array $query): array => test()->actingAs($scene->boss, 'staff')->getJson('https://localhost/reports/data/list?'.http_build_query($query))->assertOk()->json('rows');
        $top = $open($ask);
        foreach ([[0, PHP_INT_MAX, (string) Str::uuid7()], [0, 1, str_repeat('-', 36)], 'text', [['a'], 1, 2]] as $made) {
            expect($open($ask + ['cursor' => base64_encode((string) json_encode($made))]))->toBe($top);
        }
    });
});
