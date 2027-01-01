<?php

declare(strict_types=1);

namespace App\Domain\Notifications\Ways;

use App\Domain\Notifications\Choices;
use App\Domain\Notifications\StaffSms;
use App\Models\User;
use Closure;

/** Through the door of the SMS module, which keeps one event from going out twice and says why a text does not go out at all. */
final class ByText implements Way
{
    public function __construct(private readonly StaffSms $sms, private readonly Choices $choices) {}

    public function carry(object $notice, User $to, string $language, Closure $close): void
    {
        $phone = $this->choices->profile($notice->user_id)['phone'];
        $result = $phone === null ? null : $this->sms->send($phone, $language, $notice->event_id);
        $close(in_array($result?->status, ['queued', 'held'], true) ? 'sent' : 'skipped', $result === null ? 'phone' : $result->reason);
    }
}
