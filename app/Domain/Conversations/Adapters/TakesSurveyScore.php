<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Adapters;

/**
 * Marker extension (ADR 0025's shape, ADR 0035's rule): on this channel the customer can answer
 * the satisfaction survey with one tap, and the answer reaches ResponseIngest.
 *
 * SurveyArmer reads it. Without the marker no survey is sent at all: a question whose answer
 * nobody records is worse than no question — the typed "5" comes back as a new customer
 * message and reopens the ticket. Add the marker to an adapter only together with BOTH halves:
 * the score buttons (or numbers) going out, and the answer coming back.
 */
interface TakesSurveyScore {}
