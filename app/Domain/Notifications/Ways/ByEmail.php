<?php

declare(strict_types=1);

namespace App\Domain\Notifications\Ways;

use App\Domain\Branding\Emails\Emails;
use App\Domain\Notifications\Families;
use App\Domain\Notifications\NoticeWords;
use App\Mail\WrittenMail;
use App\Models\User;
use App\Support\Values\Scalar;
use Closure;
use Illuminate\Support\Facades\Mail;

/** In the company's look and the person's language. Taken first and sent then: an email cannot be called back, so it never goes twice. */
final class ByEmail implements Way
{
    public function __construct(private readonly Emails $emails, private readonly NoticeWords $words) {}

    public function carry(object $notice, User $to, string $language, Closure $close): void
    {
        /** @var array<string, mixed> $facts */
        $facts = (array) json_decode($notice->payload, true, 8, JSON_THROW_ON_ERROR);
        $ticket = is_string($facts['ticket_id'] ?? null) ? $facts['ticket_id'] : null;
        $said = $this->words->of($notice->category, $facts, $ticket, $language);
        $email = $this->emails->make(Families::all()[$notice->family]['template'] ?? 'staff_notice', $language, ['title' => $said['title'], 'text' => $said['text'], 'link' => url($said['href'])]);
        if ($close('sent')) {
            Mail::to(Scalar::text($to->getAttribute('email')))->send((new WrittenMail($email))->locale($language));
        }
    }
}
