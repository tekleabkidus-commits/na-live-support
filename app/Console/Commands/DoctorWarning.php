<?php

declare(strict_types=1);

namespace App\Console\Commands;

use RuntimeException;

/** A doctor finding that needs attention but does not mean the platform is down. */
final class DoctorWarning extends RuntimeException {}
