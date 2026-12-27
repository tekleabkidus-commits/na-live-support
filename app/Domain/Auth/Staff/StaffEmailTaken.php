<?php

declare(strict_types=1);

namespace App\Domain\Auth\Staff;

use RuntimeException;

/** This tenant already has an account with that address (active, invited or disabled). */
final class StaffEmailTaken extends RuntimeException {}
