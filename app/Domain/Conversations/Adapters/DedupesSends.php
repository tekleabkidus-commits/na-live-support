<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Adapters;

/**
 * Marker extension (ADR 0025): the channel itself recognises a repeated
 * OutboundMessage::$idempotencyKey and does not deliver the message a second time.
 *
 * SendingReconciler reads it. When a worker died in mid-send and nobody knows whether the
 * customer got the message, sending again is safe ONLY here. A channel that cannot promise
 * this must not carry the marker — absent, the message is never re-sent automatically.
 */
interface DedupesSends {}
