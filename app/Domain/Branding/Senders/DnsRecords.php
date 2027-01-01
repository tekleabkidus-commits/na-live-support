<?php

declare(strict_types=1);

namespace App\Domain\Branding\Senders;

/** What the internet's address book says about a name. One method, so that tests and Doc 18's own observer can stand in for it. */
interface DnsRecords
{
    /** @return list<string>|null the TXT texts of this name (following an alias); null when nobody answered, which is no statement about the name */
    public function texts(string $name): ?array;
}
