<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Media;

/**
 * What staff read about a customer's file that is not here (Doc 04 EC-02, EC-11, N-03): one text for each state,
 * the same in the conversation and in the customer's list of files. The key is `media_` and the state.
 */
final class FileStateTexts
{
    private const KEYS = ['media_pending', 'media_infected', 'media_failed', 'media_rejected', 'media_quarantined_pending'];

    /** @return array<string, string> */
    public static function all(): array
    {
        $texts = [];
        foreach (self::KEYS as $key) {
            $texts[$key] = __('inbox.thread.'.$key);
        }

        return $texts;
    }
}
