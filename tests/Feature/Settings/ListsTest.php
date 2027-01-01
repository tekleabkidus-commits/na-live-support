<?php

declare(strict_types=1);

use App\Domain\Settings\ListShape;
use App\Support\Settings\SettingsRepository;

require_once __DIR__.'/SettingsSupport.php';

/* Doc 09 FR-17 and Doc 10's review: two lists that were written in the code belong to the company (Doc 16 FR-08). */

it('the two lists are edited on the AI page, and what cannot be used is refused in words', function (): void {
    [, $user] = settingsScene();
    $save = static fn (string $key, mixed $value): array => settingsApi($user, 'PUT', '/values', ['changes' => [['key' => $key, 'value' => $value, 'version' => null]]])->assertOk()->json('results.0');

    $rows = collect(settingsPage($user, '/ai')->assertOk()->viewData('page')['props']['page']['rows'])->keyBy('key');
    expect($rows['ai.qa.rubric']['control'])->toBe('criteria')->and($rows['ai.qa.rubric']['said'])->toContain('(3)')
        ->and($rows['kb.review.checklist']['control'])->toBe('lines_per_language')->and(array_column($rows['kb.review.checklist']['choices'], 'value'))->toBe(['en', 'am']);

    expect($save('ai.qa.rubric', [['id' => 'c_1', 'label' => 'Said when the money arrives', 'weight' => 5]])['state'])->toBe('saved');
    foreach ([
        [], 'text', [['id' => 'a', 'label' => ' ', 'weight' => 1]], [['id' => 'a', 'label' => 'x', 'weight' => 11]], [['id' => 'a', 'label' => 'x', 'weight' => '3']],
        [['id' => 'a', 'label' => 'x', 'weight' => 1], ['id' => 'a', 'label' => 'y', 'weight' => 1]], [['id' => 'A b', 'label' => 'x', 'weight' => 1]],
        [['id' => 'a', 'label' => str_repeat('x', 161), 'weight' => 1]], [['id' => 'a', 'label' => "x\ny", 'weight' => 1]],
    ] as $bad) {
        expect($save('ai.qa.rubric', $bad)['state'])->toBe('refused');
    }
    expect($save('ai.qa.rubric', [['id' => 'a', 'label' => '', 'weight' => 1]])['message'])->toBe(__('settings.pending.list_criteria'))
        ->and($save('kb.review.checklist', ['en' => ['Fine'], 'am' => ['']])['message'])->toBe(__('settings.pending.list_lines'))
        ->and($save('sms.stop_words', ['en' => [str_repeat('x', 41)]])['message'])->toBe(__('settings.pending.list_words'));
    expect(app(SettingsRepository::class)->get('ai.qa.rubric')[0]['label'])->toBe('Said when the money arrives');
});

it('a checklist is read in the reviewer\'s language, then in English, then in whatever there is', function (): void {
    $lists = ['en' => ['One'], 'am' => ['አንድ'], 'om' => []];
    expect(ListShape::in($lists, 'am'))->toBe(['አንድ'])->and(ListShape::in($lists, 'om'))->toBe(['One'])->and(ListShape::in(['am' => ['አንድ']], 'en'))->toBe(['አንድ'])->and(ListShape::in(null, 'en'))->toBe([]);
});
