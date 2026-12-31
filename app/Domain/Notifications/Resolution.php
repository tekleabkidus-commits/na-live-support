<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

/**
 * What happens with one family of notices for one person, and why (Doc 16 FR-09, T-05, EC-04,
 * EC-05, BR-06; B6-S12). A pure function: the page shows its answer and the gate acts on it, so the
 * two can never disagree.
 *
 *   1. the person's own choice, else 2. the default of their role, else 3. the platform's.
 *
 * On top of it a MANDATE of the role: "cannot be muted", never "must be an SMS". It keeps its one
 * channel on. When that channel cannot reach the person and nothing else would, the next one does:
 * SMS, then email, then the app, which reaches everybody.
 *
 * MUTED (for an hour, for today) stops what interrupts, email and SMS. The notice still waits in
 * the bell. What is mandated comes through.
 *
 * @phpstan-type Cell array{on: bool, by: 'platform'|'role'|'own'|'mandate'|'instead', open: bool, quiet: bool}
 */
final class Resolution
{
    /** Where a mandate goes when its channel cannot reach somebody. */
    private const NEXT = ['sms' => ['email', 'in_app'], 'email' => ['in_app'], 'in_app' => ['email']];

    /**
     * @param  list<string>  $platform  the channels that are on before anybody decided
     * @param  array<string, array{on: ?bool, mandated: bool}>  $role
     * @param  array<string, bool>  $own
     * @param  array<string, bool>  $open  can the channel reach this person at all?
     * @return array<string, Cell>
     */
    public static function of(array $platform, array $role, array $own, array $open, bool $muted = false): array
    {
        $cells = [];
        foreach (Families::CHANNELS as $channel) {
            $reaches = $open[$channel] ?? false;
            $mandated = $role[$channel]['mandated'] ?? false;
            [$on, $by] = match (true) {
                $mandated => [true, 'mandate'],
                isset($own[$channel]) => [$own[$channel], 'own'],
                isset($role[$channel]['on']) => [$role[$channel]['on'], 'role'],
                default => [in_array($channel, $platform, true), 'platform'],
            };
            $cells[$channel] = ['on' => $on && $reaches, 'by' => $by, 'open' => $reaches, 'quiet' => $muted && ! $mandated && $channel !== 'in_app'];
        }
        foreach (self::NEXT as $channel => $next) {
            if (! ($role[$channel]['mandated'] ?? false) || $cells[$channel]['open']) {
                continue;
            }
            $carried = array_filter($cells, static fn (array $c, string $key): bool => $c['on'] && ! $c['quiet'] && ! ($muted && $key === 'in_app' && $c['by'] !== 'mandate'), ARRAY_FILTER_USE_BOTH);
            if ($carried !== []) {
                continue;
            }
            foreach ($next as $other) {
                if ($cells[$other]['open']) {
                    $cells[$other] = ['on' => true, 'by' => 'instead', 'open' => true, 'quiet' => false];
                    break;
                }
            }
        }

        return $cells;
    }
}
