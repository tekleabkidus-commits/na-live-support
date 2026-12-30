<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Bulk;

use DomainException;

/** The group action itself is refused, whatever tickets are chosen. */
final class BulkParamsRefused extends DomainException {}
