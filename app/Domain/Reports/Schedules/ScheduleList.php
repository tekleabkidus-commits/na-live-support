<?php

declare(strict_types=1);

namespace App\Domain\Reports\Schedules;

use App\Domain\Reports\Dashboards\Board;
use App\Domain\Reports\Dashboards\BoardReader;
use App\Domain\Reports\Exports\ExportRefused;
use App\Domain\Reports\Exports\ExportRights;
use App\Domain\Reports\Exports\ExportTarget;
use App\Domain\Reports\Exports\ExportWords;
use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Query\Names;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** What the schedule manager, the editor and the delivery history show (B5-I07 … I11). */
final class ScheduleList
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ScheduleStore $store,
        private readonly ExportWords $words,
        private readonly Names $names,
        private readonly ReportClock $clock,
        private readonly BoardReader $boards,
    ) {}

    /** @return list<array<string, mixed>> */
    public function all(User $reader, string $language): array
    {
        $rows = $this->store->all();
        $people = $this->names('users', array_merge(...array_map(static fn (ScheduleRow $row): array => [$row->ownerId, ...$row->recipients['users']], $rows)));
        $roles = $this->names('roles', array_merge(...array_map(static fn (ScheduleRow $row): array => $row->recipients['roles'], $rows)));
        $last = $this->last();

        return array_map(fn (ScheduleRow $row): array => $this->one($row, $reader, $language, $people, $roles, $last[$row->id] ?? null), $rows);
    }

    /**
     * The runs of one schedule, gaps included: what is written, and what is being made right now.
     *
     * @return array{runs: list<array<string, mixed>>, more: bool}
     */
    public function history(ScheduleRow $schedule, string $language, int $most = 30): array
    {
        $out = [];
        /** @var object{id: string, state: string, us: int|string, progress: int|string} $row */
        foreach (DB::select("SELECT id, state, progress, (extract(epoch from created_at) * 1000000)::bigint AS us FROM report_exports WHERE tenant_id = ? AND schedule_id = ? AND state IN ('queued', 'running') ORDER BY created_at DESC LIMIT 5", [$this->context->tenantId(), $schedule->id]) as $row) {
            $out[] = ['id' => $row->id, 'day' => $this->day((int) $row->us, $language), 'time' => $this->time((int) $row->us), 'outcome' => 'running', 'why' => $row->progress.'%', 'recipients' => null, 'left_out' => [], 'may_send' => false];
        }
        /** @var list<object{id: string, us: int|string, outcome: string, reason: ?string, recipients: string, repaired: bool}> $rows */
        $rows = DB::select('SELECT d.id, (extract(epoch from d.due_at) * 1000000)::bigint AS us, d.outcome, d.reason, d.recipients::text AS recipients FROM report_deliveries d WHERE d.tenant_id = ? AND d.schedule_id = ? ORDER BY d.due_at DESC LIMIT ?', [$this->context->tenantId(), $schedule->id, $most + 1]);
        foreach (array_slice($rows, 0, $most) as $row) {
            $given = json_decode($row->recipients, true);
            $people = array_map(Cast::map(...), array_values(is_array($given) ? $given : []));
            $sent = array_filter($people, static fn (array $one): bool => ($one['state'] ?? null) === 'sent');
            $out[] = [
                'id' => $row->id, 'day' => $this->day((int) $row->us, $language), 'time' => $this->time((int) $row->us), 'outcome' => $row->outcome,
                'why' => $row->reason === null ? null : $this->words->say('schedule.gap.'.$row->reason),
                'recipients' => $row->outcome === 'delivered' ? $this->count(count($sent)) : null,
                'names' => array_values(array_map(static fn (array $one): string => Cast::str($one['name'] ?? null) ?? '', $sent)),
                'left_out' => array_values(array_map(fn (array $one): string => $this->words->say('schedule.left_out.'.(Cast::str($one['reason'] ?? null) ?? 'no_reports'), ['name' => Cast::str($one['name'] ?? null) ?? '']), array_filter($people, static fn (array $one): bool => ($one['state'] ?? null) === 'left_out'))),
                'may_send' => $row->outcome !== 'delivered' && $schedule->state === 'active',
            ];
        }

        return ['runs' => $out, 'more' => count($rows) > $most];
    }

    /** The due time of one gap, for "send now". */
    public function dueOf(ScheduleRow $schedule, string $deliveryId): ?DateTimeImmutable
    {
        $due = preg_match('/^[0-9a-f-]{36}$/', $deliveryId) === 1 ? DB::table('report_deliveries')->where('tenant_id', $this->context->tenantId())->where('schedule_id', $schedule->id)->where('id', $deliveryId)->value('due_at') : null;

        return is_string($due) ? new DateTimeImmutable($due) : null;
    }

    /** @return list<array{kind: string, key: string, title: string}> what this person can put on a schedule */
    public function targets(User $user): array
    {
        $viewer = ReportViewer::of($user);
        $out = [];
        foreach (ReportBook::families() as $family) {
            if (ExportRights::opens(ExportTarget::from(['kind' => 'report', 'key' => $family]), $viewer)) {
                $out[] = ['kind' => 'report', 'key' => $family, 'title' => $this->words->family($family)];
            }
        }

        return [...$out, ...array_map(static fn (Board $board): array => ['kind' => 'dashboard', 'key' => $board->id, 'title' => $board->name], $this->boards->all($user))];
    }

    /**
     * @param  array<string, string>  $people
     * @param  array<string, string>  $roles
     * @return array<string, mixed>
     */
    private function one(ScheduleRow $row, User $reader, string $language, array $people, array $roles, ?string $last): array
    {
        $zone = $this->clock->timezone();
        $now = $this->store->now();
        $ask = Cast::map($row->filters['ask'] ?? null);
        try {
            $target = $row->target();
            $title = $this->words->target($target);
            $read = $row->ask($now, $zone);
            $eyes = ReportViewer::of($reader); // the file is the owner's, this screen is the reader's: no name they may not see (BR-04)
            $chips = $this->words->filters($read->filters, $eyes, $language);
            $chosen = [];
            foreach ($read->filters->chosen as $dimension => $values) {
                foreach ($this->names->chosen($dimension, $values, $eyes, $language) as $id => $name) {
                    $chosen[] = ['dimension' => $dimension, 'id' => (string) $id, 'label' => $name['label']];
                }
            }
        } catch (ExportRefused|InvalidArgumentException) {
            $target = null;
            $title = $row->target;
            $chips = $chosen = [];
        }
        $preset = Cast::str($ask['preset'] ?? null) ?? 'last_7_days';

        return [
            'id' => $row->id, 'name' => $row->name, 'target' => $target?->toArray(), 'title' => $title,
            'what' => implode(' · ', [$title, ...array_column($chips, 'values'), $preset === 'custom' ? (Cast::str($ask['from'] ?? null) ?? '').' – '.(Cast::str($ask['to'] ?? null) ?? '') : ($this->words->page('range.'.$preset) ?? $preset)]),
            'ask' => $ask + ['filters' => (object) []], 'chosen' => $chosen, 'format' => $row->format, 'cadence' => $row->cadence->kind, 'time' => $row->cadence->time, 'day' => $row->cadence->day,
            'when' => $this->when($row->cadence, $now->setTimezone(new DateTimeZone($zone))),
            'next' => $row->state === 'active' && $row->next !== null ? $this->next($row->next, $now, $language) : null,
            'next_at' => $row->state === 'active' ? $row->next?->setTimezone(new DateTimeZone($zone))->format(DATE_ATOM) : null, // the reader's browser says what that is on their own clock (§14)
            'recipients' => [
                ...array_map(static fn (string $id): array => ['kind' => 'role', 'id' => $id, 'name' => $roles[$id] ?? $id], array_values(array_filter($row->recipients['roles'], static fn (string $id): bool => isset($roles[$id])))),
                ...array_map(static fn (string $id): array => ['kind' => 'user', 'id' => $id, 'name' => $people[$id] ?? $id], $row->recipients['users']),
            ],
            'recipients_text' => $this->count(count($row->recipients['users']) + count($row->recipients['roles'])),
            'owner' => $people[$row->ownerId] ?? '', 'mine' => $row->ownerId === $reader->identifier(),
            'scope' => $this->words->scope($row->viewer, $language),
            'state' => $row->state, 'paused' => $row->state === 'paused' ? $this->paused($row, $reader, $language) : null, 'last' => $last,
        ];
    }

    /** @return array{reason: string, text: string, fixes: list<string>, instead: ?string, dashboard: ?string} the reason for the rule stands in the words too (owner decision, B5-S08) */
    private function paused(ScheduleRow $row, User $reader, string $language): array
    {
        $detail = $row->pausedDetail;
        $reason = $row->pausedReason ?? ScheduleGuard::BY_HAND;
        $since = Cast::str($detail['since'] ?? null);
        $mine = $row->ownerId === $reader->identifier();

        return [
            'reason' => $reason,
            'text' => $this->words->say('schedule.paused.'.($reason === ScheduleGuard::OWNER_OFF && $since === null ? 'owner_off_undated' : $reason), [
                'name' => Cast::str($detail['name'] ?? null) ?? '', 'metric' => Cast::str($detail['label'] ?? null) ?? '', 'instead' => Cast::str($detail['instead_label'] ?? null) ?? '', 'panel' => Cast::str($detail['panel'] ?? null) ?? '',
                'day' => $since === null ? '' : ExportWords::said(new DateTimeImmutable($since), $language)->setTimezone($this->clock->timezone())->isoFormat('D MMMM'),
            ]),
            'fixes' => match ($reason) {
                ScheduleGuard::OWNER_OFF, ScheduleGuard::OWNER_RIGHTS, ScheduleGuard::OWNER_SCOPE => [$mine ? 'refresh' : 'take'],
                ScheduleGuard::RETIRED => ['swap'],
                ScheduleGuard::DASHBOARD => ['edit'],
                ScheduleGuard::OUTDATED => ['dashboard', 'resume'],
                default => ['resume'],
            },
            'instead' => Cast::str($detail['instead_label'] ?? null),
            'dashboard' => str_starts_with($row->target, 'dashboard:') ? substr($row->target, 10) : null,
        ];
    }

    private function when(Cadence $cadence, DateTimeImmutable $now): string
    {
        return $this->words->say('schedule.when.'.$cadence->kind, ['time' => $cadence->time.' '.$this->words->zone($now), 'day' => $cadence->kind === 'weekly' ? $this->words->say('weekday.'.$cadence->day) : (string) $cadence->day]);
    }

    /** "Tomorrow 07:00", "Mon 08:00", "4 Aug 08:00" */
    private function next(DateTimeImmutable $next, DateTimeImmutable $now, string $language): string
    {
        $zone = new DateTimeZone($this->clock->timezone());
        $at = $next->setTimezone($zone);
        $today = $now->setTimezone($zone)->setTime(0, 0);
        $days = (int) $today->diff($at->setTime(0, 0))->days;
        $day = match (true) {
            $days === 0 => $this->words->say('schedule.today'), $days === 1 => $this->words->say('schedule.tomorrow'),
            $days < 7 => ExportWords::said($at, $language)->isoFormat('ddd'), default => ExportWords::said($at, $language)->isoFormat('D MMM')
        };

        return $day.' '.$at->format('H:i');
    }

    private function count(int $n): string
    {
        return $this->words->say($n === 1 ? 'schedule.recipient' : 'schedule.recipients', ['count' => $n]);
    }

    private function day(int $us, string $language): string
    {
        return ExportWords::said($this->local($us), $language)->isoFormat('D MMM');
    }

    private function time(int $us): string
    {
        return $this->local($us)->format('H:i');
    }

    private function local(int $us): DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.intdiv($us, 1_000_000)))->setTimezone(new DateTimeZone($this->clock->timezone()));
    }

    /**
     * @param  'users'|'roles'  $table
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function names(string $table, array $ids): array
    {
        $out = [];
        /** @var object{id: string, name: string} $row */
        foreach (DB::table($table)->where('tenant_id', $this->context->tenantId())->whereIn('id', array_values(array_unique($ids)))->get(['id', 'name']) as $row) {
            $out[$row->id] = $row->name;
        }

        return $out;
    }

    /** @return array<string, string> how the newest due time of each schedule ended */
    private function last(): array
    {
        $out = [];
        /** @var object{schedule_id: string, outcome: string} $row */
        foreach (DB::select('SELECT DISTINCT ON (schedule_id) schedule_id, outcome FROM report_deliveries WHERE tenant_id = ? ORDER BY schedule_id, due_at DESC', [$this->context->tenantId()]) as $row) {
            $out[$row->schedule_id] = $row->outcome;
        }

        return $out;
    }
}
