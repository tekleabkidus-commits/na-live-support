<?php

declare(strict_types=1);

namespace App\Domain\Branding\Senders;

use App\Domain\Branding\ThemePayload;
use App\Domain\Branding\ThemeStore;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use App\Support\Settings\LocalTime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Which addresses a company may send from (Doc 16 SEC-03, EC-11; B7-S16). The state of a domain is
 * read from its DNS records and written down with the time of the reading. There is no method that
 * sets it: an address somebody can call good is an address somebody can pretend to be.
 *
 * @phpstan-import-type Payload from ThemePayload
 *
 * @phpstan-type State array{domain: string, state: 'waiting'|'verified'|'lapsed', spf: bool, dkim: bool, dmarc: bool, checked: ?string, since: ?string}
 */
final class SenderDomains
{
    public function __construct(
        private readonly DnsRecords $dns,
        private readonly Config $config,
        private readonly TenantContext $context,
        private readonly ThemeStore $themes,
        private readonly AuditLogger $audit,
        private readonly EventPublisher $events,
        private readonly LocalTime $time,
    ) {}

    public static function domainOf(string $address): string
    {
        return strtolower(substr((string) strrchr($address, '@'), 1));
    }

    /**
     * @param  list<string>  $domains
     * @return array<string, State>
     */
    public function states(array $domains): array
    {
        $states = [];
        foreach (array_unique(array_filter($domains)) as $domain) {
            $states[$domain] = ['domain' => $domain, 'state' => 'waiting', 'spf' => false, 'dkim' => false, 'dmarc' => false, 'checked' => null, 'since' => null];
        }
        /** @var object{domain: string, state: 'waiting'|'verified'|'lapsed', spf_seen: bool, dkim_seen: bool, dmarc_seen: bool, checked: ?string, since: ?string} $row */
        foreach (DB::table('sender_domains')->whereIn('domain', array_keys($states))->get([
            'domain', 'state', 'spf_seen', 'dkim_seen', 'dmarc_seen', DB::raw('last_checked_at::text AS checked'), DB::raw("(CASE state WHEN 'lapsed' THEN lapsed_at WHEN 'verified' THEN verified_at ELSE first_seen_at END)::text AS since"),
        ]) as $row) {
            $states[$row->domain] = [
                'domain' => $row->domain, 'state' => $row->state, 'spf' => $row->spf_seen, 'dkim' => $row->dkim_seen, 'dmarc' => $row->dmarc_seen,
                'checked' => $row->checked === null ? null : $this->time->age($row->checked), 'since' => $row->since === null ? null : $this->time->stamp($row->since),
            ];
        }

        return $states;
    }

    public function mayBeUsed(string $address): bool
    {
        $domain = self::domainOf($address);

        return $domain !== '' && $this->states([$domain])[$domain]['state'] === 'verified';
    }

    /** @return list<string> the domains of the published look and of the draft */
    public function inUse(): array
    {
        $domains = [];
        foreach (array_filter([$this->themes->live()['payload'], $this->themes->draft()]) as $payload) {
            foreach (ThemePayload::SENDERS as $purpose) {
                $domains[] = self::domainOf($payload['senders'][$purpose]['address']);
            }
        }

        return array_values(array_unique(array_filter($domains)));
    }

    /**
     * Looks the domains up and writes down what was seen.
     *
     * @param  list<string>|null  $domains
     * @return int how many changed their state
     */
    public function observe(?array $domains = null, ?string $actorId = null): int
    {
        $changed = 0;
        foreach ($domains ?? $this->inUse() as $domain) {
            $seen = $this->look($domain);
            if ($seen !== null && $this->note($domain, $seen, $actorId)) {
                $changed++;
            }
        }

        return $changed;
    }

    /** @return list<array{kind: string, name: string, value: string}> what a company has to add to its DNS; empty while the platform's own mail service is not set up */
    public function wanted(string $domain): array
    {
        [$include, $selector, $target] = $this->ours();
        if ($include === '' || $selector === '') {
            return [];
        }

        return [
            ['kind' => 'TXT', 'name' => $domain, 'value' => "v=spf1 include:{$include} ~all"],
            ['kind' => 'CNAME', 'name' => "{$selector}._domainkey.{$domain}", 'value' => $target !== '' ? $target : "{$selector}.{$include}"],
            ['kind' => 'TXT', 'name' => "_dmarc.{$domain}", 'value' => 'v=DMARC1; p=quarantine'],
        ];
    }

    /** @return array{spf: bool, dkim: bool, dmarc: bool}|null null when the address book did not answer: then nothing is known and nothing changes */
    private function look(string $domain): ?array
    {
        [$include, $selector] = $this->ours();
        $spf = $this->dns->texts($domain);
        $dkim = $selector === '' ? [] : $this->dns->texts("{$selector}._domainkey.{$domain}");
        $dmarc = $this->dns->texts("_dmarc.{$domain}");
        // A policy may stand at the main domain and hold for the ones under it (RFC 7489).
        if ($dmarc === [] && substr_count($domain, '.') > 1) {
            $dmarc = $this->dns->texts('_dmarc.'.implode('.', array_slice(explode('.', $domain), -2)));
        }
        if ($spf === null || $dkim === null || $dmarc === null) {
            return null;
        }

        return [
            'spf' => $include !== '' && self::has($spf, 'v=spf1', 'include:'.$include),
            'dkim' => self::has($dkim, 'v=DKIM1') || self::has($dkim, 'k=rsa', 'p=') || self::has($dkim, 'p='),
            'dmarc' => self::has($dmarc, 'v=DMARC1'),
        ];
    }

    /** @param array{spf: bool, dkim: bool, dmarc: bool} $seen */
    private function note(string $domain, array $seen, ?string $actorId): bool
    {
        return DB::transaction(function () use ($domain, $seen, $actorId): bool {
            DB::table('sender_domains')->insertOrIgnore(['id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'domain' => $domain]);
            $old = DB::table('sender_domains')->where('domain', $domain)->lockForUpdate()->value('state');
            $all = $seen['spf'] && $seen['dkim'] && $seen['dmarc'];
            // Once verified, a missing record is a loss; never verified, it is still awaited.
            $new = $all ? 'verified' : ($old === 'waiting' ? 'waiting' : 'lapsed');
            $now = DB::raw('clock_timestamp()');
            DB::table('sender_domains')->where('domain', $domain)->update([
                'spf_seen' => $seen['spf'], 'dkim_seen' => $seen['dkim'], 'dmarc_seen' => $seen['dmarc'], 'last_checked_at' => $now, 'state' => $new,
            ] + ($new === $old ? [] : ($new === 'verified' ? ['verified_at' => $now, 'lapsed_at' => null] : ['lapsed_at' => $now])));
            if ($new === $old) {
                return false;
            }
            $said = ['domain' => $domain, 'old_state' => is_string($old) ? $old : 'waiting', 'new_state' => $new];
            $this->audit->record('branding.sender_state_changed', 'sender_domain', null, $actorId === null ? AuditActor::System : AuditActor::Staff, $said, actorId: $actorId);
            $this->events->publish('branding.sender_state_changed', ['tenant_id' => $this->context->tenantId()] + $said);

            return true;
        });
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function ours(): array
    {
        $read = fn (string $key): string => is_string($value = $this->config->get('branding.'.$key)) ? trim($value) : '';

        return [$read('spf_include'), $read('dkim_selector'), $read('dkim_target')];
    }

    /** @param list<string> $texts */
    private static function has(array $texts, string $start, string $part = ''): bool
    {
        return array_filter($texts, static fn (string $text): bool => stripos(trim($text), $start) === 0 && ($part === '' || stripos($text, $part) !== false)) !== [];
    }
}
