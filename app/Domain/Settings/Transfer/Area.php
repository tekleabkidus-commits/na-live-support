<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer;

use App\Models\User;

/**
 * One kind of configuration in a file: how it is taken apart into single changes, what is said about
 * each of them before anybody applies it, and the door it goes through. No area writes a table of
 * its own accord: `apply` calls the same service as the page for it, so a change that came from a
 * file is checked, announced and written into the audit log exactly like one made by hand (BR-07).
 *
 * @phpstan-import-type Content from ConfigFile
 *
 * @phpstan-type Verdict array{verdict: 'ready'|'look'|'blocked', code: ?string, facts: array<string, mixed>}
 */
interface Area
{
    /** The right this area's own page asks for. */
    public function right(): string;

    /**
     * @param  Content  $content
     * @return array<string, mixed> key => value, in an order in which they can be applied one after another
     */
    public function items(array $content): array;

    /**
     * @param  Content  $file
     * @return Verdict
     */
    public function look(string $key, mixed $now, mixed $incoming, array $file): array;

    /**
     * @param  array<string, mixed>  $facts  what was said about it when it was looked at
     *
     * @throws RowRefused
     */
    public function apply(string $key, mixed $value, array $facts, User $by): void;

    /** The part of the list it stands in: a group of the settings menu, or the area itself. */
    public function group(string $key): string;

    public function label(string $key): string;

    public function say(string $key, mixed $value): string;
}
