<?php

declare(strict_types=1);

namespace App\Mail;

use App\Domain\Branding\Emails\RenderedEmail;

/** The FR-17 invitation email (Doc 02 FR-17, EC-04): a first password, for days and not for minutes. */
final class InvitationMail extends BrandedMail
{
    public function __construct(
        public readonly string $inviteUrl,
        public readonly string $workspaceName,
        public readonly int $validDays,
        ?RenderedEmail $email = null,
    ) {
        $this->email = $email;
        $this->onQueue('mail');
    }

    protected function plan(): array
    {
        return ['invitation', ['link' => $this->inviteUrl, 'days' => $this->validDays], $this->workspaceName];
    }
}
