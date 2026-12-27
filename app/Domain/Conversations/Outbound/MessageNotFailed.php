<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use RuntimeException;

/** Only a failed(final) message can be retried (FR-13): anything else is sent, or still on its way. */
final class MessageNotFailed extends RuntimeException {}
