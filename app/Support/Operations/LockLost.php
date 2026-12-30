<?php

declare(strict_types=1);

namespace App\Support\Operations;

use RuntimeException;

/** The database session of a run was replaced, and another run has its lock by now: the run must end. */
final class LockLost extends RuntimeException {}
