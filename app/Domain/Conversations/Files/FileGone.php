<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Files;

use RuntimeException;

/** A reply names a file that is not this person's in this chat, or that was removed. Nothing is sent. */
final class FileGone extends RuntimeException {}
