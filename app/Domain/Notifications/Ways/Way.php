<?php

declare(strict_types=1);

namespace App\Domain\Notifications\Ways;

use App\Models\User;
use Closure;

/** One way a notice reaches a person outside the product (Doc 16 FR-09). A new way is a new class in {@see self::ALL}. */
interface Way
{
    /** @var array<string, class-string<Way>> */
    public const ALL = ['email' => ByEmail::class, 'sms' => ByText::class];

    /**
     * @param  object{user_id: string, category: string, family: string, channel: string, event_id: string, payload: string}  $notice
     * @param  Closure(string, ?string=): bool  $close  writes how it ended, once; true for the one job that took the notice
     */
    public function carry(object $notice, User $to, string $language, Closure $close): void;
}
