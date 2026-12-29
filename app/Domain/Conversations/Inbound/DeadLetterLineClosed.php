<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Inbound;

use RuntimeException;

/**
 * A re-drive that would only drop the message: the account it was sent to is not connected and
 * confirmed right now. The letter stays parked (`dead_letter_line_closed`, C-04).
 */
final class DeadLetterLineClosed extends RuntimeException {}
