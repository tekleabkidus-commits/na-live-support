<?php

declare(strict_types=1);

namespace App\Domain\Branding\Emails;

/** One email, ready to be sent: the same words twice, once with the look and once plain (Doc 16 T-02, FS-02). */
final class RenderedEmail
{
    public function __construct(
        public readonly string $subject,
        public readonly string $text,
        public readonly ?string $html,
        public readonly string $fromAddress = '',
        public readonly string $fromName = '',
    ) {}
}
