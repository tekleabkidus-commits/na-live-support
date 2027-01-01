<?php

declare(strict_types=1);

namespace App\Domain\Branding\Senders;

/** Asks the resolver of the machine. */
final class SystemDns implements DnsRecords
{
    public function texts(string $name): ?array
    {
        $records = @dns_get_record($name, DNS_TXT);
        if ($records === false) {
            return null;
        }

        return array_values(array_filter(array_map(static fn (array $r): string => is_string($r['txt'] ?? null) ? $r['txt'] : '', $records)));
    }
}
