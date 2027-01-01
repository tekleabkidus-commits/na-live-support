<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

use App\Domain\Ai\Privacy\EraseAiRecords;
use App\Domain\Automation\Privacy\EraseRuleTraces;
use App\Domain\Conversations\Privacy\EraseChatAddresses;
use App\Domain\Conversations\Privacy\EraseFiles;
use App\Domain\Conversations\Privacy\EraseMessages;
use App\Domain\Csat\Privacy\EraseSurveyAnswers;
use App\Domain\Customers\Privacy\EraseProfile;
use App\Domain\Inbox\Privacy\EraseCopies;
use App\Domain\Inbox\Privacy\EraseNotifications;
use App\Domain\Sms\Privacy\EraseSmsLog;
use App\Domain\Tickets\Privacy\EraseTicketText;

/**
 * The stages of an erasure, in their order: first the ways in are closed, then the contents go,
 * then the profile that they hang on, and the copies last.
 *
 * A module with a new table that holds something about a customer adds it to its hook, and names
 * it in registries/personal-data.php; so with a new event whose payload repeats somebody's words.
 * The build stops on a table or an event field that is not named there.
 */
final class ErasureHooks
{
    public const ORDER = [
        EraseChatAddresses::class, EraseFiles::class, EraseMessages::class, EraseTicketText::class, EraseAiRecords::class, EraseSmsLog::class,
        EraseSurveyAnswers::class, EraseRuleTraces::class, EraseNotifications::class, EraseEventWords::class, EraseProfile::class, EraseCopies::class,
    ];

    /** Counts everything once more. */
    public const VERIFICATION = 'verification';

    /** @return array<string, ErasureHook> stage => hook */
    public function all(): array
    {
        $hooks = [];
        foreach (self::ORDER as $class) {
            $hook = app($class);
            $hooks[$hook->stage()] = $hook;
        }

        return $hooks;
    }
}
