<?php

declare(strict_types=1);

namespace App\Domain\Sms\Rendering;

/**
 * SEC-05: "link targets are the platform's own surfaces (ticket status page
 * when it exists per Doc 06 §19, KB articles)". A target is a KIND + an id —
 * never a URL. `kb_article` opens Doc 10's article for a customer (ADR 0086);
 * `ticket_status` is Doc 06 §19's future page and resolves to nothing until it
 * exists (an unresolved {{link}} follows the template's on_missing policy).
 *
 * `test` marks the link of a test-send: the page opens the same, and is never counted (N-14).
 */
final readonly class LinkTarget
{
    public const KINDS = ['kb_article', 'ticket_status'];

    public function __construct(public string $kind, public string $id, public string $language = 'en', public bool $test = false)
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('a link target is one of the platform surfaces (SEC-05)');
        }
    }
}
