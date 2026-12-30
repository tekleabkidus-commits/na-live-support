<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use DomainException;

/**
 * One message row holds at most MessageRepository::MAX_BODY_BYTES bytes (the table's
 * own check). A text — or one part of a split text — that is longer is refused before
 * the insert, so the door can answer 422 instead of failing on the constraint.
 */
final class BodyTooLong extends DomainException {}
