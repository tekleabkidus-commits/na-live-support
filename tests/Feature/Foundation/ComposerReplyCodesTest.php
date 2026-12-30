<?php

declare(strict_types=1);

use App\Support\Problem\ErrorCode;

/*
 * The reply path's stable codes (Doc 07 FR-29, Doc 04 T-03, C-04): a page decides on these
 * strings, so they are pinned here together with their titles in both launch languages.
 */

it('the reply path\'s new stable codes exist and have a title in English and in Amharic', function (): void {
    foreach (['queued_send_owner_mismatch', 'idempotency_key_reused', 'transition_not_applied'] as $value) {
        $code = ErrorCode::from($value);

        $en = (string) __($code->titleI18nKey(), [], 'en');
        $am = (string) __($code->titleI18nKey(), [], 'am');

        expect($en)->not->toBe($code->titleI18nKey())
            ->and($am)->not->toBe($code->titleI18nKey())
            ->and($am)->not->toBe($en);
    }

    $en = (string) __('inbox.composer.transition_not_applied', ['state' => 'X'], 'en');
    $am = (string) __('inbox.composer.transition_not_applied', ['state' => 'X'], 'am');

    expect($en)->toBe('the ticket is now X')
        ->and($am)->toContain('X')
        ->and($am)->not->toBe($en);
});
