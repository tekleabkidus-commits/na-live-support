<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Reports\Live\FloorPoke;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\Support\ReportTicket;
use Database\Seeders\Support\ReportWorld;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Doc 15, a match night to look at (B5-S01 §B): the live floor and its wall with seven queues, nineteen people and every
 * kind of alert that does not need a real line. An invented company; it refuses to run outside local/testing/ci.
 *
 *   php artisan db:seed --class=LiveFloorDemoSeeder     then sign in as night-boss@fixture.example (browser-fixture-password)
 *
 * The night is about NOW, so every run puts the old company aside and builds a new one. Presence ends after 90 seconds
 * without a browser: NIGHT_KEEP=1 only signs the people in again and leaves the rest as it is.
 */
final class LiveFloorDemoSeeder extends Seeder
{
    public const TENANT = 'Demo Match Night';

    public const BOSS = 'night-boss@fixture.example';

    /** A leader of one department, without the right to people's figures. */
    public const LEADER = 'night-leader@fixture.example';

    /** key => [department en, am, queue, strategy, places per person, responsible gaming, minutes that its tickets wait] */
    private const QUEUES = [
        'deposits' => ['Payments', 'ክፍያዎች', 'Deposits', 'round_robin', 5, false, [31, 29, 27, 24, 21, 19, 17, 15, 13, 12, 10, 9, 7, 6, 5, 3, 2, 1]],
        'withdrawals' => ['Payments', 'ክፍያዎች', 'Withdrawals', 'load_based', 5, false, [14, 13, 12, 11, 9, 8, 7, 6, 4, 3, 2, 1]],
        'bonuses' => ['Bonuses', 'ጉርሻዎች', 'Bonuses', 'round_robin', 5, false, [9, 8, 6, 5, 4, 2, 1]],
        'verification' => ['Verification', 'ማረጋገጫ', 'Verification', 'skill_based', 5, false, [22, 18, 15, 11, 7, 3]],
        'safer' => ['Responsible gaming', 'ኃላፊነት የተሞላበት ጨዋታ', 'ኃላፊነት የተሞላበት ጨዋታ', 'round_robin', 5, true, [3, 1]],
        'general' => ['General', 'አጠቃላይ', 'General', 'round_robin', 5, false, [2]],
        'vip' => ['General', 'አጠቃላይ', 'VIP', 'skill_based', 5, false, [1]],
    ];

    /** name, queues, open tickets, status, minutes in it, handled, resolved, rating, languages, places of their own */
    private const PEOPLE = [
        ['Sara Bekele', ['deposits'], 5, 'online', 72, 34, 29, 4.8, ['am', 'en'], null],
        ['ሃና ግርማ', ['deposits'], 5, 'online', 125, 31, 27, 4.9, ['am'], null],
        ['አቤል ጸጋዬ', ['deposits', 'withdrawals'], 4, 'lost', 11, 21, 18, 4.5, ['am'], null],
        ['Dawit Bekele', ['deposits', 'withdrawals'], 4, 'online', 42, 28, 24, 4.6, ['am', 'en'], null],
        ['ካልኪዳን አሰፋ', ['deposits'], 2, 'online', 181, 9, 8, 4.9, ['am'], 2],
        ['ሰላም ኃይሌ', ['deposits', 'general'], 1, 'online', 4, 12, 11, 4.7, ['am'], null],
        ['Yonas Tesfaye', ['bonuses'], 0, 'away', 12, 19, 17, 4.4, ['am', 'en'], null],
        ['Meron Haile', ['withdrawals'], 4, 'online', 95, 24, 21, 4.6, ['en'], null],
        ['Bereket Alemu', ['withdrawals'], 3, 'online', 58, 22, 20, 4.3, ['am'], null],
        ['ትዕግስት ሙሉጌታ', ['withdrawals'], 4, 'online', 133, 26, 23, 4.7, ['am'], null],
        ['Nahom Fikru', ['bonuses'], 3, 'online', 77, 17, 15, 4.5, ['en'], null],
        ['Rahel Negash', ['bonuses'], 4, 'online', 64, 20, 18, 4.8, ['am', 'en'], null],
        ['Samuel Getachew', ['verification'], 3, 'online', 88, 14, 12, 4.2, ['en'], null],
        ['Lidya Mekonnen', ['verification'], 0, 'away', 26, 11, 9, 4.6, ['am'], null],
        ['Bethel Abebe', ['safer'], 2, 'online', 141, 8, 7, 4.9, ['am', 'en'], null],
        ['Eyob Tilahun', ['safer'], 1, 'online', 52, 6, 5, 4.8, ['am'], null],
        ['Kaleb Desta', ['general', 'vip'], 2, 'online', 37, 13, 12, 4.7, ['en'], null],
        ['Almaz Worku', ['general'], 0, 'offline', 0, 0, 0, null, ['am'], null],
        ['Henok Girma', ['general'], 0, 'away', 8, 10, 9, 4.1, ['am', 'en'], null],
    ];

    /** @return list<array{queues: list<string>, open: int, status: string, minutes: int, handled: int, resolved: int, rating: ?float, languages: list<string>, own: ?int}> */
    private static function crew(): array
    {
        return array_values(array_map(static fn (array $one): array => ['queues' => $one[1], 'open' => $one[2], 'status' => $one[3], 'minutes' => $one[4], 'handled' => $one[5], 'resolved' => $one[6], 'rating' => $one[7], 'languages' => $one[8], 'own' => $one[9]], self::PEOPLE));
    }

    private const CUSTOMERS = ['አበበ ታደሰ', 'Mekdes Alemu', 'ሰላም ወርቁ', 'Tariku Bekele', 'ፍቅርተ ደሳለኝ', 'Biruk Assefa', 'ሄለን መኮንን', 'Solomon Tadesse', 'ዮናስ ከበደ', 'Martha Girma', 'ተስፋዬ ሀብቴ', 'Kidist Lemma'];

    private ReportWorld $world;

    /** @var array<string, string> */
    private array $queues = [];

    /** @var array<string, string> */
    private array $departments = [];

    private int $customer = 0;

    public function run(): void
    {
        $accounts = new BrowserFixtureSeeder;
        $boss = $accounts->authorizedScenarioAgent(self::TENANT, self::BOSS);
        $this->enter($boss->tenantId());
        $stands = DB::table('queues')->exists();
        if ($stands && ! filter_var(getenv('NIGHT_KEEP'), FILTER_VALIDATE_BOOL)) {
            $this->putAside($boss->tenantId());
            $boss = $accounts->authorizedScenarioAgent(self::TENANT, self::BOSS);
            $this->enter($boss->tenantId());
            $stands = false;
        }
        if (! $stands) {
            $boss->forceFill(['name' => 'Marta Gebre'])->save();
            $this->world = new ReportWorld($boss->tenantId());
            $people = $this->people($boss);
            $this->world->atOnce(fn () => $this->night($people));
            foreach ($this->late as $write) {
                $write();
            }
            $leader = $accounts->authorizedScenarioAgent(self::TENANT, self::LEADER);
            $role = \App\Models\Role::query()->firstOrCreate(['name' => 'Floor leader'], ['color' => 'role-agent', 'permissions' => ['reports.view', 'reports.supervisor.live', 'tickets.view', 'conversations.view'], 'scopes' => ['tickets' => 'Dept', 'conversations' => 'Dept', 'customers' => 'Dept', 'reports' => 'Dept']]);
            $leader->forceFill(['name' => 'Solomon Tadesse', 'role_id' => $role->getKey()])->save();
            $this->world->insert('user_departments', ['user_id' => $leader->identifier(), 'department_id' => $this->departments['Bonuses'], 'kind' => 'direct']);
            app(CapabilityCacheInvalidator::class)->forgetUser($leader);
            foreach (Cast::strings(DB::table('tickets')->whereNotIn('status', ['closed', 'resolved'])->pluck('id')->all()) as $ticket) {
                app(ListProjector::class)->recomputeTicket($ticket); // the inbox opens a ticket from its list row
            }
        }
        $this->present($boss);
        app(RlsSession::class)->clear();
        app(TenantContext::class)->clear();
    }

    /** @return list<User> in the order of PEOPLE */
    private function people(User $boss): array
    {
        $out = [];
        foreach (self::PEOPLE as $n => $person) {
            $out[] = User::query()->firstOrCreate(['email' => "night-{$n}@fixture.example"], ['tenant_id' => $boss->tenantId(), 'role_id' => $boss->getAttribute('role_id'), 'name' => $person[0], 'password' => 'not-a-login', 'password_set_at' => null]);
        }

        return $out;
    }

    /** @param list<User> $people */
    private function night(array $people): void
    {
        $w = $this->world;
        foreach (self::QUEUES as $key => [$department, $amharic, $name, $strategy, $places, $rg]) {
            if (! isset($this->departments[$department])) {
                [$this->departments[$department], $queue] = $w->department($department, $places, $rg);
                $this->table('departments')->where('id', $this->departments[$department])->update(['name' => json_encode(['en' => $department, 'am' => $amharic]), 'position' => count($this->departments)]);
            } else {
                $queue = $w->insert('queues', ['department_id' => $this->departments[$department], 'name' => $name, 'capacity_per_agent' => $places, 'is_rg' => false, 'position' => 2]);
            }
            $this->queues[$key] = $queue;
            $this->table('queues')->where('id', $queue)->update(['name' => $name, 'assignment_strategy' => $strategy] + ($strategy === 'skill_based' ? ['skill_fallback' => 'wait'] : []));
        }
        $policy = $w->insert('sla_policies', ['name' => 'First reply in 10 minutes', 'clock_mode' => 'calendar', 'position' => 1]);

        foreach (self::QUEUES as $key => $queue) {
            foreach ($queue[6] as $i => $minutes) {
                $ticket = $this->waits($key, $minutes + 0.4);
                if ($key === 'verification' && $i < 4) {
                    $this->noSkill($ticket, $key, $minutes);
                }
                $ticket->save();
            }
        }
        $held = [];
        foreach (self::crew() as $n => ['queues' => $queues, 'open' => $open, 'handled' => $handled, 'resolved' => $resolved, 'rating' => $rating, 'languages' => $languages, 'own' => $own]) {
            $user = $people[$n]->identifier();
            foreach ($queues as $queue) {
                $w->insert('queue_members', ['queue_id' => $this->queues[$queue], 'user_id' => $user, 'kind' => 'direct']);
            }
            $w->insert('agent_assignment_stats', ['user_id' => $user, 'open_assigned' => $open]);
            $w->insert('user_skills', ['user_id' => $user, 'languages' => '{'.implode(',', $languages).'}']);
            if ($own !== null) {
                $w->insert('user_routing_capacity', ['user_id' => $user, 'capacity' => $own, 'set_by' => $user, 'reason' => '[FIXTURE] in training']);
            }
            for ($i = 0; $i < $open; $i++) {
                $nth = $n * 5 + $i;
                $since = 2 + ($nth * 11) % 47; // when the promise became an alarm
                $ago = $since + 14;
                $held[$n][] = $ticket = $this->waits($queues[$i % count($queues)], $ago)->assigned($this->ago($ago - 2), $user);
                // A handful of promises are close, three were missed; the others were answered in time.
                match (true) {
                    in_array($nth, [0, 15, 50], true) => $ticket->sla($policy, 'First reply in 10 minutes', 'first_response', $this->ago($ago), 600, breached: $this->ago($since), warned: $this->ago($since + 3)),
                    $nth % 7 === 2 => $ticket->sla($policy, 'First reply in 10 minutes', 'first_response', $this->ago($ago), 3600, warned: $this->ago($since)),
                    default => $ticket->reply($this->ago($ago - 4), $user),
                };
                $ticket->status($this->ago($ago - 2), 'open', 'system')->save();
            }
            for ($i = 0; $i < $handled; $i++) {
                // Since midnight, and never more than fits into it: the night is young when this runs at one in the morning.
                $ago = min($this->sinceMidnight() - 3, 12 + ($i * 37 + $n * 11) % 300);
                $done = $this->waits($queues[$i % count($queues)], $ago + 2)->assigned($this->ago($ago + 1), $user)->reply($this->ago($ago), $user);
                if ($i < $resolved) {
                    $done->resolved($this->ago(max(1, $ago - 6)), $user);
                    $saved = $done->save();
                    if ($rating !== null && $i % 3 === 0) {
                        $w->rating($this->ago(max(0.9, $ago - 7)), $saved->customerId, $saved->id, null, 'human', $i % 10 < ($rating - 4) * 10 ? 5 : 4, $this->ago(max(0.5, $ago - 8)));
                    }
                } else {
                    $done->resolved($this->ago(max(1, $ago - 6)), null, 'system')->save();
                }
            }
        }
        foreach ($held[2] ?? [] as $ticket) { // the tickets of the one whose browser fell silent
            $this->late[] = fn () => $w->insert('rescue_flags', ['ticket_id' => $ticket->id, 'reason' => 'heartbeat_lost', 'flagged_at' => $w->at($this->ago(9))]);
        }
        $this->helpers($people);
        $w->event($this->ago(17), 'channel.health.changed', ['channel' => 'telegram_business', 'channel_ref_id' => (string) Str::uuid7(), 'status' => 'degraded']);
    }

    /**
     * Two people help in VIP for a while.
     *
     * @param  list<User>  $people
     */
    private function helpers(array $people): void
    {
        foreach ([11 => 161, 16 => 161, 6 => 139] as $n => $minutes) {
            $queue = $n === 6 ? 'deposits' : 'vip';
            if (in_array($queue, self::crew()[$n]['queues'], true)) {
                continue;
            }
            $until = $this->world->at($this->ago(-$minutes));
            $user = $people[$n]->identifier();
            $grant = $this->world->insert('user_permission_overrides', ['user_id' => $user, 'permission' => 'tickets.assign_self', 'effect' => 'allow', 'reason' => '[FIXTURE] pulled in', 'granted_by' => $user, 'expires_at' => $until]);
            $this->world->insert('queue_members', ['queue_id' => $this->queues[$queue], 'user_id' => $user, 'kind' => 'temporary', 'granted_by' => $user, 'override_id' => $grant, 'expires_at' => $until]);
        }
    }

    private function waits(string $queue, float $minutes): ReportTicket
    {
        $name = self::CUSTOMERS[$this->customer++ % count(self::CUSTOMERS)];
        $customer = $this->world->customer((string) $this->customer, 'am', $this->ago($minutes + 1));
        $this->late[] = fn () => $this->table('customers')->where('id', $customer)->update(['display_name' => $name]);
        $chat = $this->world->chat($customer);
        $this->world->message($this->ago($minutes), $chat, 'customer');
        $ticket = $this->world->ticket($this->ago($minutes), $chat, ['department_id' => $this->departments[self::QUEUES[$queue][0]], 'number' => 4600 + $this->customer]);

        return $ticket->waits($this->ago($minutes), $this->queues[$queue]);
    }

    private function noSkill(ReportTicket $ticket, string $queue, int $minutes): void
    {
        $this->late[] = fn () => $this->world->insert('routing_decisions', [
            'ticket_id' => $ticket->id, 'queue_id' => $this->queues[$queue], 'trigger' => 'created', 'outcome' => 'waiting', 'strategy' => 'skill_based', 'eligible_count' => 0,
            'record' => json_encode(['steps' => [['n' => 1, 'input' => ['note_code' => 'strategy.skill.hold', 'note_slots' => ['language' => 'am']]]]]), 'snapshot' => '{}', 'at' => $this->world->at($this->ago($minutes)),
        ]);
    }

    /** @var list<\Closure(): mixed> what names a row of the night: written after all its rows */
    private array $late = [];

    private function present(User $boss): void
    {
        $status = app(AgentStatus::class);
        foreach (self::crew() as $n => ['status' => $state, 'minutes' => $minutes]) {
            $user = User::query()->where('email', "night-{$n}@fixture.example")->first();
            if ($user === null) {
                continue;
            }
            match ($state) {
                'lost' => $status->set($user, 'away', 'heartbeat_lost'),
                default => $status->set($user, $state),
            };
            if ($n === 5) {
                $status->force($boss, $user->identifier(), 'online');
                $status->heartbeat($user);
            }
            DB::connection('pgsql_platform')->update("UPDATE agent_statuses SET since = clock_timestamp() - ? * interval '1 minute' WHERE user_id = ?", [$minutes, $user->identifier()]);
        }
        FloorPoke::changed();
    }

    /** Local time of the company, some minutes ago. */
    private function ago(float $minutes): string
    {
        return $this->now()->modify('-'.(int) round($minutes * 60).' seconds')->format('Y-m-d H:i:s');
    }

    private function sinceMidnight(): float
    {
        return ($this->now()->getTimestamp() - $this->now()->setTime(0, 0)->getTimestamp()) / 60;
    }

    private ?DateTimeImmutable $now = null;

    private function now(): DateTimeImmutable
    {
        return $this->now ??= (new DateTimeImmutable('@'.intdiv(app(ReportClock::class)->nowUs(), 1_000_000)))->setTimezone(new DateTimeZone('Africa/Addis_Ababa'));
    }

    private function table(string $table): \Illuminate\Database\Query\Builder
    {
        return DB::connection('pgsql_platform')->table($table);
    }

    private function putAside(string $tenant): void
    {
        $aside = substr(str_replace('-', '', $tenant), -8);
        DB::connection('pgsql_platform')->update("UPDATE users SET email = ? || '-' || email WHERE tenant_id = ?", [$aside, $tenant]);
        $this->table('tenants')->where('id', $tenant)->update(['name' => self::TENANT.' '.$aside, 'slug' => 'night-aside-'.$aside]);
    }

    private function enter(string $tenant): void
    {
        app(TenantContext::class)->clear();
        app(TenantContext::class)->bind($tenant, ResolutionSource::Console);
        app(RlsSession::class)->set($tenant);
    }
}
