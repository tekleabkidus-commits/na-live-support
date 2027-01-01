<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Media;

/**
 * The virus scan every file passes before it is stored (Doc 04 AC-05/EC-11, ADR 0031).
 *
 * ONE RULE for every implementation: Clean and Infected are answers ABOUT THE FILE, given
 * by a scanner that looked at it. Everything else — not reachable, too slow, refused,
 * quota used up, an answer nobody recognises — is Unavailable, and the caller holds the
 * file. An implementation never guesses Clean. `of_this_file` says that the scanner WAS there and
 * could not scan this one (it cannot open it, for example): waiting for the scanner does not help then.
 */
interface MediaScanner
{
    /**
     * @param  resource  $stream  positioned at the start of the bytes to scan
     * @return array{verdict: ScanVerdict, signature: ?string, of_this_file?: bool}
     */
    public function scan($stream): array;

    /** The largest file this scanner accepts; null when it sets no limit of its own. */
    public function maxBytes(): ?int;
}
