<?php

declare(strict_types=1);

namespace App\Domain\Automation\Webhooks;

use DomainException;

/**
 * SEC-02: a destination that cannot stand on the list. `$field` and `$reason` are stable words (C-04); the
 * screen has a sentence for each. An address the SSRF rules refuse also carries SsrfRules::CODE.
 */
final class WebhookDestinationRefused extends DomainException
{
    public function __construct(string $message, public readonly string $reason, public readonly string $field = 'url')
    {
        parent::__construct($message);
    }

    /** @return array<string, list<string>> */
    public function errors(): array
    {
        $ssrf = $this->field === 'url' && ! in_array($this->reason, ['already_listed', 'too_long'], true);

        return [$this->field => $ssrf ? [SsrfRules::CODE, $this->reason] : [$this->reason]];
    }
}
