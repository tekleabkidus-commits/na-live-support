<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer;

use RuntimeException;

/** One row that could not be applied. The message is the sentence the person reads. */
final class RowRefused extends RuntimeException {}
