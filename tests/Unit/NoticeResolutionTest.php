<?php

declare(strict_types=1);

use App\Domain\Notifications\Resolution;

/* Doc 16 T-05, AC-06: the truth table of the three layers, the mandate, the mute and the way that is closed. */

const NOTICE_OPEN = ['in_app' => true, 'email' => true, 'sms' => true];
const NOTICE_NO_PHONE = ['in_app' => true, 'email' => true, 'sms' => false];

/** What arrives, with who decided it: "in_app:platform email:own". @param array<string, mixed> $cells */
function noticeGoes(array $cells): string
{
    return implode(' ', array_map(static fn (string $c): string => $c.':'.$cells[$c]['by'], array_keys(array_filter($cells, static fn (array $c): bool => $c['on'] && ! $c['quiet']))));
}

it('asks the person first, then the role, then the platform', function (?bool $own, ?bool $role, bool $platform, bool $on, string $by): void {
    $cell = Resolution::of($platform ? ['email'] : [], $role === null ? [] : ['email' => ['on' => $role, 'mandated' => false]], $own === null ? [] : ['email' => $own], NOTICE_OPEN)['email'];
    expect($cell['on'])->toBe($on)->and($cell['by'])->toBe($by);
})->with([
    [null, null, true, true, 'platform'], [null, null, false, false, 'platform'],
    [null, true, false, true, 'role'], [null, false, true, false, 'role'], [null, true, true, true, 'role'], [null, false, false, false, 'role'],
    [true, null, false, true, 'own'], [false, null, true, false, 'own'], [true, false, false, true, 'own'], [false, true, true, false, 'own'],
    [true, true, true, true, 'own'], [false, false, false, false, 'own'],
]);

it('a mandate goes over a person\'s off and over the mute, on its own channel alone', function (): void {
    $role = ['in_app' => ['on' => null, 'mandated' => true]];
    expect(noticeGoes(Resolution::of([], $role, ['in_app' => false, 'email' => true], NOTICE_OPEN)))->toBe('in_app:mandate email:own')
        ->and(noticeGoes(Resolution::of([], $role, ['in_app' => false, 'email' => true], NOTICE_OPEN, true)))->toBe('in_app:mandate');
});

it('a mandate whose way is closed takes the next one, and only when nothing else arrives', function (): void {
    $role = ['sms' => ['on' => null, 'mandated' => true]];
    // The drawn case (K08): everything off by the person, no phone. Email carries it.
    $cells = Resolution::of(['in_app'], $role, ['in_app' => false, 'email' => false], NOTICE_NO_PHONE);
    expect(noticeGoes($cells))->toBe('email:instead')->and($cells['sms'])->toMatchArray(['on' => false, 'by' => 'mandate', 'open' => false]);
    // The app already carries it: "cannot be muted" is kept, and nobody asked for a mail.
    expect(noticeGoes(Resolution::of(['in_app'], $role, [], NOTICE_NO_PHONE)))->toBe('in_app:platform');
    // Muted: what lies in the bell interrupts nobody, so the mandate needs a way that does.
    expect(noticeGoes(Resolution::of(['in_app'], $role, [], NOTICE_NO_PHONE, true)))->toBe('in_app:platform email:instead');
    // With a phone it is the SMS and nothing else.
    expect(noticeGoes(Resolution::of([], $role, [], NOTICE_OPEN, true)))->toBe('sms:mandate');
});

it('the mute stops email and SMS and leaves the bell', function (): void {
    expect(noticeGoes(Resolution::of(['in_app', 'email'], [], ['sms' => true], NOTICE_OPEN, true)))->toBe('in_app:platform');
});

it('a way that cannot reach somebody is never on', function (): void {
    expect(Resolution::of([], [], ['sms' => true], NOTICE_NO_PHONE)['sms'])->toMatchArray(['on' => false, 'by' => 'own', 'open' => false]);
});
