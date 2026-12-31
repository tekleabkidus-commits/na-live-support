<?php

declare(strict_types=1);

namespace App\Mail;

use App\Domain\Branding\Emails\RenderedEmail;

/** An email whose words were finished when it was asked for: every one but the two with a class of their own. */
final class WrittenMail extends BrandedMail
{
    public function __construct(RenderedEmail $email)
    {
        $this->email = $email;
        $this->onQueue('mail');
    }

    protected function plan(): array
    {
        return ['staff_notice', ['title' => '', 'text' => ''], '']; // never asked: the email is always there
    }
}
