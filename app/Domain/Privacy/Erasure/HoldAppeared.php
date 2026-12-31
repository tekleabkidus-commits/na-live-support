<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

use RuntimeException;

/** A legal hold that nobody has decided about covers what is being erased. Trying again would not help. */
final class HoldAppeared extends RuntimeException {}
