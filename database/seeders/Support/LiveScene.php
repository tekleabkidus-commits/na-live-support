<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use App\Domain\Inbox\Status\AgentStatus;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * A floor at work, written down to the minute (Doc 15 FR-10): what every tile, queue and person of the live floor must
 * show can be counted by hand from this file. Everything lies a few minutes back, and the company's clock stands at noon,
 * so "today" and "yesterday" are the same whenever it runs.
 *
 *   Payments   queue Deposits, places for 5: Sara, Hana, and Abel for a while (temporary)
 *     waiting  A 40 min · B 10 min · one spam · one from a test chat (neither counts)
 *     held     E Sara, first reply due soon (warned) · F Hana, first reply missed 4 min ago
 *     today    H resolved by Sara, rated 5 · I resolved by Sara yesterday
 *   Bonuses    queue Bonuses, places for 3: Abel
 *     waiting  C 5 min
 *     held     G Abel
 *   Safer play the one responsible-gaming queue: nobody
 *     waiting  D 3 min
 *   Verification has no queue
 */
final class LiveScene
{
    public readonly ReportWorld $world;

    public readonly string $payments;

    public readonly string $deposits;

    public readonly string $bonuses;

    public readonly string $bonusQueue;

    public readonly string $safer;

    public readonly string $saferQueue;

    public readonly string $verification;

    public readonly string $team;

    /** @var array<string, ReportTicket> */
    public array $tickets = [];

    /** @param array<string, User> $people sara, hana, abel: people who may open tickets */
    public function __construct(public readonly string $tenantId, public readonly array $people)
    {
        $this->world = new ReportWorld($tenantId, self::noonZone());
        $this->world->insert('tenant_settings', ['key' => 'tenant.display_timezone', 'value' => json_encode($this->world->zone), 'version' => 1]);
        [$this->payments, $this->deposits] = $this->world->department('Payments', 5);
        [$this->bonuses, $this->bonusQueue] = $this->world->department('Bonuses', 3);
        [$this->safer, $this->saferQueue] = $this->world->department('Safer play', 5, rg: true);
        $this->verification = $this->world->insert('departments', ['name' => ['en' => 'Verification', 'am' => 'ማረጋገጫ'], 'slug' => 'verification-'.substr($tenantId, -6), 'position' => 9]);
        $this->platform('queues')->where('id', $this->deposits)->update(['name' => 'Deposits']);
        $this->team = $this->world->team('Evening');
        $this->member($this->deposits, 'sara');
        $this->member($this->deposits, 'hana');
        $this->member($this->bonusQueue, 'abel');
        $this->member($this->deposits, 'abel', 120);
        $this->world->insert('team_members', ['team_id' => $this->team, 'user_id' => $people['sara']->identifier()]);
        foreach (['sara' => 1, 'hana' => 1, 'abel' => 1] as $name => $open) {
            $this->world->insert('agent_assignment_stats', ['user_id' => $people[$name]->identifier(), 'open_assigned' => $open]);
        }
        $this->work();
    }

    /** Local time of the company, some minutes ago. */
    public function ago(float $minutes): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone($this->world->zone)))->modify('-'.(int) round($minutes * 60).' seconds')->format('Y-m-d H:i:s');
    }

    /** A zone in which it is about noon now. */
    public static function noonZone(): string
    {
        $east = 12 - (int) gmdate('G');

        return $east === 0 ? 'Etc/GMT' : sprintf('Etc/GMT%+d', -$east);
    }

    public function member(string $queueId, string $who, ?float $forMinutes = null): void
    {
        $user = $this->people[$who]->identifier();
        $row = ['queue_id' => $queueId, 'user_id' => $user, 'kind' => 'direct'];
        if ($forMinutes !== null) {
            $until = $this->world->at($this->ago(-$forMinutes));
            $grant = $this->world->insert('user_permission_overrides', ['user_id' => $user, 'permission' => 'tickets.assign_self', 'effect' => 'allow', 'reason' => '[FIXTURE] pulled in', 'granted_by' => $user, 'expires_at' => $until]);
            $row = ['kind' => 'temporary', 'granted_by' => $user, 'override_id' => $grant, 'expires_at' => $until] + $row;
        }
        $this->world->insert('queue_members', $row);
    }

    /** Signs people in, or away. Needs the company bound, because it goes the way a browser goes. */
    public function present(string ...$who): void
    {
        foreach ($who as $name) {
            app(AgentStatus::class)->set($this->people[$name], 'online');
        }
    }

    public function waiting(string $name, float $minutes, string $department, string $queue, ?string $chat = null): ReportTicket
    {
        $chat ??= $this->world->chat($this->world->customer($name, createdAt: $this->ago($minutes + 1)));
        $this->world->message($this->ago($minutes), $chat, 'customer');

        return $this->tickets[$name] = $this->world->ticket($this->ago($minutes), $chat, ['department_id' => $department])->waits($this->ago($minutes), $queue);
    }

    private function work(): void
    {
        $w = $this->world;
        $sara = $this->people['sara']->identifier();
        $hana = $this->people['hana']->identifier();
        $abel = $this->people['abel']->identifier();
        $policy = $w->insert('sla_policies', ['name' => 'Fixture promise', 'clock_mode' => 'calendar', 'position' => 1]);

        $this->waiting('A', 40, $this->payments, $this->deposits)->save();
        $this->waiting('B', 10, $this->payments, $this->deposits)->save();
        $this->waiting('C', 5, $this->bonuses, $this->bonusQueue)->save();
        $this->waiting('D', 3, $this->safer, $this->saferQueue)->save();
        $this->waiting('Spam', 50, $this->payments, $this->deposits)->spam($this->ago(49))->save();
        $widget = $w->insert('widgets', ['key_id' => $w->insert('tenant_keys', $this->key()), 'name' => '[FIXTURE] test widget', 'test_mode' => true]);
        $this->waiting('Test', 55, $this->payments, $this->deposits, $w->chat($w->customer('Test'), 'webchat', $widget))->save();

        $this->waiting('E', 20, $this->payments, $this->deposits)->assigned($this->ago(18), $sara, $sara)
            ->sla($policy, 'Fixture promise', 'first_response', $this->ago(20), 1800, warned: $this->ago(2))->status($this->ago(18), 'open', 'system')->save();
        $this->waiting('F', 30, $this->payments, $this->deposits)->assigned($this->ago(28), $hana, $hana)
            ->sla($policy, 'Fixture promise', 'first_response', $this->ago(30), 1560, breached: $this->ago(4), warned: $this->ago(9))->status($this->ago(28), 'open', 'system')->save();
        $this->waiting('G', 90, $this->bonuses, $this->bonusQueue)->assigned($this->ago(80), $abel, $abel)->reply($this->ago(75), $abel)->status($this->ago(75), 'open', 'staff', $abel)->save();
        $h = $this->waiting('H', 120, $this->payments, $this->deposits)->assigned($this->ago(110), $sara, $sara)->reply($this->ago(100), $sara)->resolved($this->ago(60), $sara)->save();
        $i = $this->waiting('I', 1500, $this->payments, $this->deposits)->assigned($this->ago(1490), $sara, $sara)->reply($this->ago(1480), $sara)
            ->sla($policy, 'Fixture promise', 'first_response', $this->ago(1500), 600, breached: $this->ago(1485))->resolved($this->ago(1450), $sara)->save();
        $this->rate($h, 60, 30, 5);
        $this->rate($i, 1450, 1440 + 720 + 30, 1); // the day before: never in today's average
    }

    /** The answer to "how was it", some minutes ago. */
    public function rate(ReportTicket $ticket, float $sentAgo, float $answeredAgo, int $score): void
    {
        $answeredAgo = min($answeredAgo, $sentAgo - 1);
        $this->world->rating($this->ago($sentAgo), $ticket->customerId, $ticket->id, null, 'human', $score, $this->ago($answeredAgo));
    }

    /** @return array<string, mixed> */
    private function key(): array
    {
        $hash = hash('sha256', $this->tenantId.'live');

        return ['kind' => 'widget', 'prefix' => 'fx'.substr($hash, 0, 8), 'hash' => $hash, 'label' => '[FIXTURE] live scene'];
    }

    private function platform(string $table): \Illuminate\Database\Query\Builder
    {
        return DB::connection('pgsql_platform')->table($table);
    }
}
