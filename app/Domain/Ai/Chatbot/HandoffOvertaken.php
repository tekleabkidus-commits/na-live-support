<?php

declare(strict_types=1);

namespace App\Domain\Ai\Chatbot;

use RuntimeException;

/** Thrown in HandoffDecision's `beforeTheTicket`: the chat changed while the summary was written; nothing was made. */
final class HandoffOvertaken extends RuntimeException {}
