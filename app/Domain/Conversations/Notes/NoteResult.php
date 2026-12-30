<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Notes;

use App\Models\Message;

/** What the note writer did under a key: the note, and whether THIS call created it (Doc 07 FR-29). */
final readonly class NoteResult
{
    public function __construct(public Message $note, public bool $created) {}
}
