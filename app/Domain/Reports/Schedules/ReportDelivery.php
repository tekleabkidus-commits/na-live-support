<?php

declare(strict_types=1);

namespace App\Domain\Reports\Schedules;

use App\Domain\Reports\Exports\ExportRow;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The one place where Reports tells somebody something (H-28). How it reaches a person is Document 16's: ReportBell hands
 * it to the one gate.
 *
 * A scheduled report goes to staff only, by the bell and by an email that holds a link and no number (P15-19): the file is
 * fetched under the reader's own sign-in, and the door asks for their right to reports once more.
 */
final class ReportDelivery
{
    public function __construct(
        private readonly ScheduleStore $schedules,
        private readonly ScheduleGuard $guard,
        private readonly Recipients $recipients,
        private readonly ReportBell $bell,
        private readonly AuditLogger $audit,
    ) {}

    public function exportEnded(ExportRow $export): void
    {
        if ($export->state === 'canceled') {
            return;
        }
        if ($export->scheduleId === null) {
            $this->bell->ring($export->state === 'done' ? ReportBell::READY : ReportBell::FAILED, $export->id, [$export->requestedBy], ['export_id' => $export->id, 'kind' => $export->state]);

            return;
        }
        $schedule = $this->schedules->find($export->scheduleId);
        if ($schedule === null) {
            return; // deleted while its last file was being made: nobody is waiting for it any more
        }
        DB::transaction(fn () => $export->state === 'done' ? $this->deliver($schedule, $export) : $this->gap($schedule, $export));
    }

    /** A due time without a file, whatever the cause. It stands in the history, and somebody hears of it (FS-04). */
    public function missed(ScheduleRow $schedule, DateTimeImmutable $due, string $reason, bool $ring = true): void
    {
        $this->write($schedule, $due, 'missed', $reason, null, [], $ring);
    }

    public function notStarted(ScheduleRow $schedule, DateTimeImmutable $due): void
    {
        $this->write($schedule, $due, 'failed', 'not_started', null, [], true);
    }

    private function deliver(ScheduleRow $schedule, ExportRow $export): void
    {
        ['people' => $people, 'left_out' => $leftOut] = $this->recipients->resolve($schedule->recipients);
        if ($people === []) {
            $this->write($schedule, $this->due($export), 'failed', 'nobody', $export->id, array_map(static fn (array $one): array => $one + ['state' => 'left_out'], $leftOut), true);

            return;
        }
        $told = array_map(fn (User $user): array => ['id' => $user->identifier(), 'name' => Cast::str($user->getAttribute('name')) ?? '', 'state' => 'sent', 'email' => $this->address($user) !== null], $people);
        $id = $this->schedules->record($schedule->id, $this->due($export), 'delivered', null, $export->id, [...$told, ...array_map(static fn (array $one): array => $one + ['state' => 'left_out'], $leftOut)]);
        if ($id === null) {
            return; // this due time is already written: nobody gets the same report twice
        }
        $this->audit->record('report.delivery.sent', 'report_schedule', $schedule->id, AuditActor::System, [
            'delivery_id' => $id, 'export_id' => $export->id, 'due_at' => $this->due($export)->format(DATE_ATOM), 'recipients' => array_column($told, 'id'), 'left_out' => $leftOut, 'params' => $export->params, 'scope' => $export->viewer->toArray(),
        ]);
        $this->bell->ring(ReportBell::DELIVERED, $id, array_column($told, 'id'), ['export_id' => $export->id, 'schedule_id' => $schedule->id]);
    }

    private function gap(ScheduleRow $schedule, ExportRow $export): void
    {
        $this->write($schedule, $this->due($export), 'failed', $export->failure ?? 'not_made', $export->id, [], true);
        $trouble = $export->state === 'refused' ? $this->guard->trouble($schedule) : null;
        if ($trouble !== null) {
            $this->guard->pause($schedule, $trouble['reason'], $trouble['detail']);
        }
    }

    /**
     * @param  'failed'|'missed'  $outcome
     * @param  list<array<string, mixed>>  $recipients
     */
    private function write(ScheduleRow $schedule, DateTimeImmutable $due, string $outcome, string $reason, ?string $exportId, array $recipients, bool $ring): void
    {
        $id = $this->schedules->record($schedule->id, $due, $outcome, $reason, $exportId, $recipients);
        if ($id === null) {
            return;
        }
        $this->audit->record('report.delivery.'.$outcome, 'report_schedule', $schedule->id, AuditActor::System, ['delivery_id' => $id, 'export_id' => $exportId, 'due_at' => $due->format(DATE_ATOM), 'reason' => $reason]);
        if ($ring) {
            $this->bell->ring(ReportBell::STOPPED, $id, $this->bell->keepersOf($schedule->ownerId), ['schedule_id' => $schedule->id, 'kind' => $outcome]);
        }
    }

    private function due(ExportRow $export): DateTimeImmutable
    {
        return new DateTimeImmutable(Cast::str($export->params['now'] ?? null) ?? 'now');
    }

    private function address(User $user): ?string
    {
        $address = $user->getAttribute('email');

        return is_string($address) && filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : null;
    }
}
