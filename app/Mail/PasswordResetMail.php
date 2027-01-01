<?php

declare(strict_types=1);

namespace App\Mail;

use App\Domain\Branding\Emails\RenderedEmail;

/**
 * The FR-16 reset email (Doc 02 FR-16, §14). One template for every address that gets it, with no
 * name, no role and nothing else that depends on the account (SEC-01); an address without an account
 * gets nothing at all.
 */
final class PasswordResetMail extends BrandedMail
{
    public function __construct(
        public readonly string $resetUrl,
        public readonly string $workspaceName,
        public readonly int $validMinutes,
        ?RenderedEmail $email = null,
    ) {
        $this->email = $email;
        $this->onQueue('mail');
    }

    protected function plan(): array
    {
        return ['reset', ['link' => $this->resetUrl, 'minutes' => $this->validMinutes], $this->workspaceName];
    }
}
