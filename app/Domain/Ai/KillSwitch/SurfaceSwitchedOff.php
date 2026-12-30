<?php

declare(strict_types=1);

namespace App\Domain\Ai\KillSwitch;

use RuntimeException;

/**
 * A switch covers this work (FR-18), or came to cover it while the answer was being written. Nothing
 * is broken and a retry cannot help: the work ends, and its result is neither stored nor shown.
 */
final class SurfaceSwitchedOff extends RuntimeException {}
