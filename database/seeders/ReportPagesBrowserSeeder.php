<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Reports\Store\Filler;
use App\Domain\Reports\Store\Projector;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\Support\ReportWorld;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Doc 15, the browser proof of the report pages (reports-pages.spec.ts): one company with six weeks behind it, a
 * supervisor who may see everything, and a reader who sees one department and no names. The same past on every run: no
 * chance is involved. All of it is synthetic (CLAUDE.md §8). Refuses to run outside local/testing/ci (the base seeder).
 */
final class ReportPagesBrowserSeeder extends Seeder
{
    public const TENANT = 'Fixture Reports';

    public const BOSS = 'reports-boss@fixture.example';

    public const READER = 'reports-reader@fixture.example';

    private const TALK = ['Deposit not credited', 'Withdrawal delayed', 'ተቀማጭ አልገባም', 'Bonus not applied', 'የመለያ ማረጋገጫ ዘገየ', 'Password reset'];

    public function run(): void
    {
        $accounts = new BrowserFixtureSeeder;
        $boss = $accounts->authorizedScenarioAgent(self::TENANT, self::BOSS);
        $reader = $accounts->authorizedScenarioAgent(self::TENANT, self::READER);
        $role = Role::query()->firstOrCreate(['name' => 'Fixture report reader'], ['color' => 'role-agent', 'permissions' => ['reports.view', 'tickets.view'], 'scopes' => ['tickets' => 'Dept', 'conversations' => 'Dept', 'customers' => 'Dept', 'reports' => 'Dept']]);
        $reader->forceFill(['role_id' => $role->getKey()])->save();
        // Every run starts as a first visit: the inbox's coach marks are up again, as on a fresh database.
        DB::connection('pgsql_platform')->table('inbox_user_prefs')->whereIn('user_id', [$boss->identifier(), $reader->identifier()])->update(['prefs' => '{}', 'updated_at' => DB::raw('clock_timestamp()')]);
        if (DB::table('departments')->where('slug', 'like', 'fixture-payments-%')->exists()) {
            return; // the past is written once
        }

        $boss->forceFill(['name' => 'Marta Gebre'])->save();
        $people = [];
        foreach (['ሃና ግርማ', 'Sara Bekele', 'Dawit Alemu'] as $i => $name) {
            $people[] = User::query()->firstOrCreate(['email' => "reports-agent-{$i}@fixture.example"], ['tenant_id' => $boss->tenantId(), 'name' => $name, 'password' => 'not-a-login', 'password_set_at' => null]);
        }

        // All of the past or none of it: half a world would be taken for a finished one on the next run.
        DB::connection('pgsql_platform')->transaction(fn () => $this->past(new ReportWorld($boss->tenantId()), $people, $reader->identifier()));

        app(TenantContext::class)->clear();
        app(TenantContext::class)->bind($boss->tenantId(), ResolutionSource::Console);
        app(RlsSession::class)->set($boss->tenantId());
        app(Filler::class)->fill();
        app(Projector::class)->drain();
        app(RlsSession::class)->clear();
        app(TenantContext::class)->clear();
    }

    /** @param list<User> $people */
    private function past(ReportWorld $w, array $people, string $reader): void
    {
        [$payments, $deposits] = $w->department('Fixture Payments', 6);
        [$identity, $checks] = $w->department('Fixture Verification', 6);
        $w->insert('user_departments', ['user_id' => $reader, 'department_id' => $payments, 'kind' => 'direct']);
        $team = $w->team('Fixture crew');
        foreach ($people as $person) {
            $w->membership($team, $person->identifier(), $w->day(-7));
        }
        $today = (new \DateTimeImmutable('today', new \DateTimeZone($w->zone)))->format('Y-m-d');
        $policy = $w->insert('sla_policies', ['name' => 'Payments standard', 'position' => 1, 'clock_mode' => 'calendar', 'targets' => []]);

        // From a Monday six weeks ago until yesterday: a few more tickets each week, replies that get faster.
        for ($day = 0; $w->day($day, '') < $today; $day++) {
            $many = 4 + intdiv($day, 7) + ($day % 7 === 4 ? 3 : 0);
            for ($n = 0; $n < $many; $n++) {
                $this->ticket($w, $day, $n, $people[($day + $n) % 3]->identifier(), $n % 4 === 3 ? [$identity, $checks] : [$payments, $deposits], $policy);
            }
            $this->assistant($w, $day);
        }
    }

    /** @param array{0: string, 1: string} $where */
    private function ticket(ReportWorld $w, int $day, int $n, string $agent, array $where, string $policy): void
    {
        $at = static fn (int $minutes): string => (new \DateTimeImmutable($w->day($day, '08:00')))->modify('+'.($n * 75 + $minutes).' minutes')->format('Y-m-d H:i:s');
        $wait = max(2, 14 - intdiv($day, 4) + $n % 3); // minutes to the first reply
        $customer = $w->customer('Customer '.($day * 7 + $n) % 90, $n % 3 === 1 ? 'am' : 'en', $w->day(-1));
        $chat = $w->chat($customer);
        $w->message($at(0), $chat, 'customer');
        $ticket = $w->ticket($at(0), $chat, ['department_id' => $where[0], 'subject' => '[FIXTURE] '.self::TALK[($day + $n) % 6], 'priority' => ['normal', 'normal', 'high', 'urgent'][$n % 4], 'source' => $n % 2 === 0 ? 'ai_handoff' : 'agent'])
            ->waits($at(0), $where[1])->assigned($at(1), $agent)->reply($at($wait), $agent);
        $late = $wait > 13;
        $ticket->sla($policy, 'Payments standard', 'first_response', $at(0), 780, $late ? null : $at($wait), $late ? $at(13) : null);
        $done = $day % 11 !== 10 || $n > 1;
        if ($done) {
            $ticket->resolved($at($wait + 25 + $n * 6), $agent);
            if (($day * 3 + $n) % 13 === 0) {
                $ticket->reopened($at($wait + 200))->resolved($at($wait + 260), $agent);
            }
        }
        $ticket->save();
        if ($done) {
            $w->rating($at($wait + 60 + $n * 6), $customer, $ticket->id, $chat, 'human', $n % 5 === 4 ? null : [5, 4, 5, 3][($day + $n) % 4]);
        }
    }

    private function assistant(ReportWorld $w, int $day): void
    {
        for ($n = 0; $n < 5; $n++) {
            $local = $w->day($day, sprintf('%02d:20:00', 9 + $n * 2));
            $customer = $w->customer('AI customer '.$day.'-'.$n, 'en', $w->day(-1));
            $chat = $w->chat($customer);
            $w->message($local, $chat, 'customer');
            $solved = ($day + $n) % 5 < 3;
            $w->decision($local, $chat, 'chatbot', 'chatbot_turn', $solved ? 'resolve' : 'handoff', [
                'intent' => ['deposit_status', 'withdrawal_status', 'bonus_question'][$n % 3], 'confidence' => $solved ? 0.9 : 0.45,
                'response_payload' => $solved ? [] : ['handoff_reason' => ['low_confidence', 'customer_request', 'policy'][$n % 3]],
            ]);
            if ($solved) {
                $w->rating($local, $customer, null, $chat, 'ai', [4, 5, 3][$n % 3]);
            }
        }
    }
}
