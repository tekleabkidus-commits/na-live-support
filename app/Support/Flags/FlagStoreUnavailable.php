<?php

declare(strict_types=1);

namespace App\Support\Flags;

use RuntimeException;

/** Doc 16 FS-03: the switches cannot be read or written now. Every module holds the state it had. */
final class FlagStoreUnavailable extends RuntimeException {}
