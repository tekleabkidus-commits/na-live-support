<?php

declare(strict_types=1);

use App\Domain\Audit\Holds\HoldService;
use App\Domain\Audit\Retention\AuditPartitions;
use App\Domain\Audit\Retention\AuditRetention;
use App\Domain\Conversations\Retention\MessagesRetention;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/AuditSupport.php';

/*
| Doc 17 FR-10, EC-03, AC-07: legal holds, and the retention run that must respect them. Made-up
| entries only; the schedule of both deletions is off.
*/

/** An old month of its own: June 2020 stands in the first partition, so it is split off for the test. */
function oldAuditMonth(Closure $test): void
{
    $owner = DB::connection('pgsql_migrator');
    $start = collect(app(AuditPartitions::class)->existing('audit_log'))->firstWhere('from', null);
    $rename = function (string $from, string $to) use ($owner, $start): void {
        $owner->statement('ALTER TABLE audit_log DETACH PARTITION audit_log_start');
        $owner->statement("ALTER TABLE audit_log ATTACH PARTITION audit_log_start FOR VALUES FROM ({$from}) TO ('{$start['to']} 00:00:00+00')");
    };
    $rename("'2020-07-01 00:00:00+00'", $start['to']);
    app(AuditPartitions::class)->create('audit_log', 'audit_log_2020_06', CarbonImmutable::parse('2020-06-01', 'UTC'));
    try {
        $test();
    } finally {
        $owner->statement('DROP TABLE IF EXISTS audit_log_2020_06');
        $rename('MINVALUE', $start['to']);
    }
}

function retention(bool $dryRun = false): array
{
    return asPlatformWorker(static fn (): array => app(AuditRetention::class)->run(CarbonImmutable::parse('2026-11-20', 'UTC'), $dryRun));
}

function holdBy(Tenant $tenant, array $scope, string $reason = 'Court case fixture'): string
{
    return asTenant($tenant, function () use ($scope, $reason): string {
        $id = app(HoldService::class)->create(User::factory()->create(['name' => 'Compliance Fixture']), $scope, $reason);
        commitFixtures();

        return $id;
    });
}

it('FR-10/FR-11: old entries go, held ones and those of a company that keeps them longer stay, and the seals still prove what is left', function (): void {
    [$plain, $longer, $held] = [auditCompany('2020-06-09'), auditCompany('2020-06-09'), auditCompany('2020-06-09')];
    try {
        oldAuditMonth(function () use ($plain, $longer, $held): void {
            foreach ([$plain, $longer, $held] as $tenant) {
                auditDays($tenant, ['2020-06-10' => 3, '2020-06-11' => 2]);
                advanceChain($tenant, '2020-06-13');
            }
            asTenant($longer, fn () => app(SettingsRepository::class)->set('audit.retention.months', 120));
            commitFixtures();
            $one = auditTable($held, 'audit_log')->orderBy('occurred_at')->first();
            holdBy($held, ['scope' => 'object', 'object_type' => 'ticket', 'object_id' => $one->entity_id]);

            // First only a look: nothing goes.
            expect(retention(dryRun: true)[0])->toMatchArray(['removed' => 9, 'kept' => 1])->and(auditTable($plain, 'audit_log')->count())->toBe(5);

            expect(retention()[0]['companies'])->toEqualCanonicalizing([$plain->identifier() => ['removed' => 5, 'held' => 0], $held->identifier() => ['removed' => 4, 'held' => 1]]);
            $old = fn (Tenant $t): int => auditTable($t, 'audit_log')->where('occurred_at', '<', '2020-07-01')->count();
            expect($old($plain))->toBe(0)->and($old($longer))->toBe(5)->and($old($held))->toBe(1);

            // The check knows what retention removed, and still finds what somebody else changes.
            $report = verifyChain($held, '2020-06-10', '2020-06-11');
            expect($report['status'])->toBe('ok')->and(array_column($report['days'], 'removed'))->toBe([2, 2])->and(verifyChain($plain, '2020-06-10')['status'])->toBe('ok')
                ->and(verifyChain($longer, '2020-06-10')['status'])->toBe('ok');
            tamper($held, 'DELETE FROM audit_log WHERE id = ?', [$one->id]);
            expect(verifyChain($held, '2020-06-10')['days'][0]['break']['kind'])->toBe('entry_missing');

            // The run is on the record, per company.
            expect(json_decode((string) auditTable($plain, 'audit_log')->where('action_key', 'audit.retention.executed')->value('payload'), true))->toMatchArray(['before' => '2020-07-01', 'entries_removed' => 5]);
            // The rebuilt month is as closed as the one before it.
            expect(DB::connection('pgsql_migrator')->scalar("SELECT has_table_privilege('app', 'audit_log_2020_06', 'INSERT, UPDATE, DELETE')"))->toBeFalse()
                ->and(retention())->toBe([]);
        });
    } finally {
        cleanupTenants([$plain->identifier(), $longer->identifier(), $held->identifier()]);
    }
});

it('EC-03: a hold made between the count and the drop wins: the check stands inside the transaction that drops', function (): void {
    $tenant = auditCompany('2020-06-09');
    try {
        oldAuditMonth(function () use ($tenant): void {
            auditDays($tenant, ['2020-06-10' => 3]);
            advanceChain($tenant, '2020-06-13');
            // The count has seen no hold; the hold is committed; then the drop begins.
            $made = false;
            DB::connection('pgsql_migrator')->beforeExecuting(function (string $sql) use ($tenant, &$made): void {
                if (! $made && str_contains($sql, 'LOCK TABLE audit_holds')) {
                    $made = true;
                    holdBy($tenant, ['scope' => 'tenant']);
                }
            });
            expect(retention()[0]['companies'][$tenant->identifier()])->toBe(['removed' => 0, 'held' => 3])
                ->and($made)->toBeTrue()->and(auditTable($tenant, 'audit_log')->where('occurred_at', '<', '2020-07-01')->count())->toBe(3);
        });
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('FR-10/AC-03: retention never covers up what somebody did to an entry: a month that does not check out stays whole, and a break stays a break', function (): void {
    [$deleted, $changed, $unsealed, $clean] = $all = [auditCompany('2020-06-09'), auditCompany('2020-06-09'), auditCompany('2020-06-09'), auditCompany('2020-06-09')];
    try {
        oldAuditMonth(function () use ($deleted, $changed, $unsealed, $clean, $all): void {
            foreach ($all as $tenant) {
                auditDays($tenant, ['2020-06-10' => 3]);
                if ($tenant !== $unsealed) {
                    advanceChain($tenant, '2020-06-13');
                }
            }
            $one = auditTable($deleted, 'audit_log')->orderBy('occurred_at')->first();
            holdBy($deleted, ['scope' => 'object', 'object_type' => 'ticket', 'object_id' => $one->entity_id]);
            tamper($deleted, 'DELETE FROM audit_log WHERE id = ?', [$one->id]);
            tamper($changed, "UPDATE audit_log SET actor_label = 'somebody else' WHERE id = ?", [auditTable($changed, 'audit_log')->orderBy('occurred_at')->value('id')]);
            $kind = fn (Tenant $t): ?string => verifyChain($t, '2020-06-10')['days'][0]['break']['kind'] ?? null;
            expect($kind($deleted))->toBe('entry_missing')->and($kind($changed))->toBe('entry_changed');

            $month = retention()[0];
            expect($month['companies'])->toBe([$clean->identifier() => ['removed' => 3, 'held' => 0]])
                ->and($month['refused'])->toEqualCanonicalizing([$deleted->identifier(), $changed->identifier(), $unsealed->identifier()])
                ->and($kind($deleted))->toBe('entry_missing')->and($kind($changed))->toBe('entry_changed')->and($kind($clean))->toBeNull();
            $left = fn (Tenant $t): int => auditTable($t, 'audit_log')->where('occurred_at', '<', '2020-07-01')->count();
            expect(array_map($left, $all))->toBe([2, 3, 3, 0])
                // It is said where the owner looks, and each run says it again.
                ->and(auditTable($changed, 'audit_log')->where('action_key', 'audit.verify.mismatch')->count())->toBe(1)
                ->and(retention()[0]['refused'])->toHaveCount(3);
        });
    } finally {
        cleanupTenants(array_map(static fn (Tenant $t): string => $t->identifier(), $all));
    }
});

it('FR-10/AC-03: a day counts only what the run itself took: an entry that vanishes while it works is still missed afterwards', function (): void {
    $tenant = auditCompany('2020-06-09');
    try {
        oldAuditMonth(function () use ($tenant): void {
            auditDays($tenant, ['2020-06-10' => 3]);
            advanceChain($tenant, '2020-06-13');
            $ids = auditTable($tenant, 'audit_log')->orderBy('occurred_at')->pluck('id');
            // The check has passed; then somebody takes one; then the drop begins.
            $taken = false;
            DB::connection('pgsql_migrator')->beforeExecuting(function (string $sql) use ($tenant, $ids, &$taken): void {
                if (! $taken && str_contains($sql, 'LOCK TABLE audit_holds')) {
                    $taken = true;
                    tamper($tenant, 'DELETE FROM audit_log WHERE id = ?', [$ids[0]]);
                }
            });
            expect(retention()[0]['companies'][$tenant->identifier()])->toBe(['removed' => 2, 'held' => 0])->and($taken)->toBeTrue()
                ->and(auditTable($tenant, 'audit_day_seals')->where('day', '2020-06-10')->value('expired_count'))->toBe(2)
                ->and(verifyChain($tenant, '2020-06-10')['days'][0]['break']['kind'])->toBe('entry_missing');
        });
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('FR-10: each kind of hold covers what it says, a period narrows it, and the preview counts the same', function (): void {
    bindTenant($tenant = createTenant());
    $sara = User::factory()->create(['name' => 'Sara']);
    $ticket = (string) Illuminate\Support\Str::uuid7();
    auditEntry(by: $sara);
    auditEntry(entityId: $ticket);
    auditEntry(payload: ['ticket_id' => $ticket]);                       // names it as a related object
    App\Support\Audit\AuditOrigin::actingFor($sara->identifier(), null, fn () => auditEntry());
    $today = now('UTC')->toDateString();
    $service = app(HoldService::class);
    $reader = App\Domain\Audit\Reading\Reader::of($sara);
    $count = fn (array $scope): int => $service->preview($reader, $scope, exact: true)['count'];

    expect($count(['scope' => 'tenant']))->toBe(4)->and($count(['scope' => 'actor', 'actor_id' => $sara->identifier()]))->toBe(2)
        ->and($count(['scope' => 'object', 'object_type' => 'ticket', 'object_id' => $ticket]))->toBe(2)
        ->and($count(['scope' => 'range', 'starts_on' => $today, 'ends_on' => $today]))->toBe(4)
        ->and($count(['scope' => 'tenant', 'ends_on' => '2020-01-01']))->toBe(0);

    foreach ([['scope' => 'actor', 'actor_id' => $sara->identifier()], ['scope' => 'object', 'object_type' => 'ticket', 'object_id' => $ticket], ['scope' => 'range', 'starts_on' => $today, 'ends_on' => $today]] as $i => $scope) {
        $expected = [2, 2, 4][$i];
        $id = $service->create($sara, $scope, 'Fixture reason');
        $covered = DB::scalar('SELECT count(*) FROM audit_log a WHERE '.App\Domain\Audit\Holds\HoldMatcher::entry('a')." AND a.action_key = 'ticket.priority_changed'");
        expect($covered)->toBe($expected);
        $service->release($sara, $id, 'Case closed');
        expect(DB::scalar('SELECT count(*) FROM audit_log a WHERE '.App\Domain\Audit\Holds\HoldMatcher::entry('a')))->toBe(0);
    }
});

it('AC-07/BR-02: making and releasing a hold are high entries with their reasons, and a released hold cannot be released again', function (): void {
    bindTenant(createTenant());
    $sara = User::factory()->create(['name' => 'Sara']);
    $id = app(HoldService::class)->create($sara, ['scope' => 'tenant'], 'Regulator letter fixture');
    app(HoldService::class)->release($sara, $id, 'Letter withdrawn');

    expect(DB::table('audit_log')->where('entity_id', $id)->orderBy('id')->get(['action_key', 'visibility', 'reason'])->map(fn ($r) => (array) $r)->all())->toBe([
        ['action_key' => 'audit.hold.created', 'visibility' => 'high', 'reason' => 'Regulator letter fixture'],
        ['action_key' => 'audit.hold.released', 'visibility' => 'high', 'reason' => 'Letter withdrawn'],
    ])->and(fn () => app(HoldService::class)->release($sara, $id, 'Once more'))->toThrow(ValidationException::class);
});

it('Doc 04 EC-09: a hold on a customer, a ticket or the company also keeps their messages from the message retention', function (): void {
    [$tenant, $conversation, $ticket] = ticketFixture();
    $sara = User::factory()->create();
    $held = fn (): bool => (bool) DB::scalar('SELECT '.App\Domain\Audit\Holds\HoldMatcher::conversation('c').' FROM conversations c WHERE c.id = ?', [$conversation->identifier()]);
    expect($held())->toBeFalse();
    foreach ([['scope' => 'tenant'], ['scope' => 'object', 'object_type' => 'customer', 'object_id' => $conversation->customer_id], ['scope' => 'object', 'object_type' => 'ticket', 'object_id' => $ticket->identifier()], ['scope' => 'object', 'object_type' => 'conversation', 'object_id' => $conversation->identifier()]] as $scope) {
        $id = app(HoldService::class)->create($sara, $scope, 'Fixture reason');
        expect($held())->toBeTrue();
        app(HoldService::class)->release($sara, $id, 'Fixture over');
        expect($held())->toBeFalse();
    }
});

it('D-11: both deletions are off, and by hand they only count, unless somebody says --force', function (): void {
    foreach (['audit:retention', 'messages:retention'] as $command) {
        $event = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, $command));
        expect($event)->not->toBeNull()->and($event->filtersPass(app()))->toBeFalse("{$command} must not run before the owner says so");
    }
    expect(runScheduledCommand('audit:retention'))->toBe(0)->and(Artisan::output())->toContain('switched off')->toContain('nothing deleted')
        ->and(runScheduledCommand('messages:retention'))->toBe(0)->and(Artisan::output())->toContain('switched off')->toContain('nothing deleted')
        ->and(app(MessagesRetention::class)->preview(CarbonImmutable::now('UTC')))->toBe([]);
});

it('FR-10: a company cannot keep its log for less than 24 months', function (): void {
    bindTenant(createTenant());
    expect(fn () => app(SettingsRepository::class)->set('audit.retention.months', 23))->toThrow(ValidationException::class);
});
