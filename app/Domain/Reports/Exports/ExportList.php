<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\MetricRefused;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** What a person sees of exports: their own, those that a schedule sent them, and what a file would hold before it is made. */
final class ExportList
{
    public const SHOWN = 100;

    public function __construct(
        private readonly TenantContext $context,
        private readonly ExportWords $words,
        private readonly ExportPanels $panels,
        private readonly ExportRights $rights,
        private readonly MetricRegistry $registry,
        private readonly MetricQuery $query,
        private readonly ReportClock $clock,
    ) {}

    /** @return list<array<string, mixed>> newest first */
    public function of(User $user, string $language): array
    {
        $names = [];
        /** @var list<object> $rows */
        $rows = DB::select('SELECT '.ExportRow::COLUMNS.' FROM report_exports e WHERE e.tenant_id = ? AND ((e.requested_by = ? AND e.schedule_id IS NULL) OR '.self::SENT.') ORDER BY e.created_at DESC, e.id DESC LIMIT '.self::SHOWN, [$this->context->tenantId(), $user->identifier(), self::reader($user)]);
        $exports = array_map(ExportRow::from(...), $rows);
        /** @var object{id: string, name: string} $schedule */
        foreach (DB::table('report_schedules')->where('tenant_id', $this->context->tenantId())->whereIn('id', array_values(array_filter(array_map(static fn (ExportRow $export): ?string => $export->scheduleId, $exports))))->get(['id', 'name']) as $schedule) {
            $names[$schedule->id] = $schedule->name;
        }

        return array_map(fn (ExportRow $export): array => $this->one($export, $user, $language, $names[$export->scheduleId ?? ''] ?? null), $exports);
    }

    /**
     * Who may take a file: whoever asked for it, and, of a scheduled one, those it was sent to. The right is asked again at
     * the door: to export for one's own, to see reports for one that was sent (FR-17).
     */
    public function mayFetch(ExportRow $export, User $user): bool
    {
        if ($export->scheduleId === null) {
            return $export->requestedBy === $user->identifier() && $this->rights->mayExport($user) && $this->rights->mayView($user);
        }

        return $this->rights->mayView($user)
            && DB::selectOne('SELECT 1 AS yes FROM report_exports e WHERE e.tenant_id = ? AND e.id = ? AND '.self::SENT, [$this->context->tenantId(), $export->id, self::reader($user)]) !== null;
    }

    /**
     * One's own file is a look of one's own: who sees less today gets a new one, not the old one (SEC-03, BR-04). A scheduled
     * file shows what its owner may see, whoever it was sent to (FR-17).
     */
    public function fits(ExportRow $export, User $user): bool
    {
        try {
            return $export->scheduleId !== null || $this->rights->stillFits($user, $export);
        } catch (ExportRefused) {
            return false; // the report it was made of is gone, so nobody can say what is in it
        }
    }

    private const SENT = "EXISTS (SELECT 1 FROM report_deliveries d WHERE d.tenant_id = e.tenant_id AND d.export_id = e.id AND d.outcome = 'delivered' AND d.recipients @> ?::jsonb)";

    private static function reader(User $user): string
    {
        return json_encode([['id' => $user->identifier(), 'state' => 'sent']], JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    public function one(ExportRow $export, User $user, string $language, ?string $schedule = null): array
    {
        $now = $this->local($this->clock->nowUs());
        try {
            $target = ExportTarget::read($export->target);
            $ask = $export->ask($this->clock->timezone());
            $title = $this->words->target($target);
            $chips = $this->words->chips($ask, $export->writtenWith, $language, $now);
            $name = $export->fileName ?? ExportFiles::name($title, $ask->range->firstDay(), $ask->range->lastDay(), $export->format);
        } catch (ExportRefused|InvalidArgumentException) {
            $target = null; // of a time when there was a report or a filter that is gone now
            $title = $name = $export->fileName ?? $export->reference;
            $chips = [];
        }
        $running = in_array($export->state, ['queued', 'running'], true);
        $narrowed = $export->state === 'done' && $export->there && ! $this->fits($export, $user);
        $elapsed = $export->startedUs === null ? 0 : (int) (($now->getTimestamp()) - intdiv($export->startedUs, 1_000_000));

        return [
            'id' => $export->id, 'title' => $title, 'name' => $name, 'format' => $export->format, 'state' => $export->state, 'chips' => $chips,
            'mine' => $export->scheduleId === null, 'schedule' => $schedule,
            'progress' => $export->progress,
            'step' => $running ? $this->words->say('step.'.match (true) {
                $export->state === 'queued' => $export->attempts > 0 ? 'again' : 'waiting', $export->progress < 70 => 'reading', $export->progress < 90 => 'writing', default => 'storing'
            }) : null,
            'left' => $export->state === 'running' && $export->progress >= 10 && $elapsed >= 2 ? $this->left((int) ceil($elapsed * (100 - $export->progress) / $export->progress)) : null,
            'asked' => $this->words->moment($this->local($export->createdUs), $language),
            'until' => $export->expiresUs === null ? null : $this->words->moment($this->local($export->expiresUs), $language),
            'there' => $export->state === 'done' && $export->there && ! $narrowed,
            'narrowed' => $narrowed,
            'size' => $export->bytes === null ? null : $this->size($export->bytes),
            'rows' => $export->rows,
            'skipped' => array_map(static fn (array $one): array => ['title' => Cast::str($one['title'] ?? null) ?? '', 'text' => Cast::str($one['text'] ?? null) ?? ''], $export->skipped),
            'reference' => $export->reference,
            'why' => match ($export->state) {
                'refused' => $this->words->say('refused.'.($export->failure ?? 'no_view'), ['at' => $this->local($export->createdUs)->format('H:i')]),
                'failed' => $this->words->say('failed.text'),
                default => null,
            },
            'without_people' => $export->state === 'refused' && $export->failure === ExportRefused::PEOPLE && $target?->kind !== null,
            'may_retry' => $export->scheduleId === null && in_array($export->state, ['failed', 'canceled'], true) || ($export->scheduleId === null && $export->state === 'done' && (! $export->there || $narrowed)),
        ];
    }

    /** A guess from the pace so far: seconds while it is soon, whole minutes when it is not. */
    private function left(int $seconds): string
    {
        return match (true) {
            $seconds <= 90 => $this->words->say('step.left', ['seconds' => max(1, $seconds)]),
            default => $this->words->say('step.left_minutes', ['minutes' => (int) ceil($seconds / 60)]),
        };
    }

    /**
     * What will be in the file, before anybody commits to it (B5-I01): the chips, and what will be left out (B5-I04).
     *
     *
     * @return array{title: string, chips: list<string>, business_hours: bool, scope: string, left_out: list<array{title: string, reason: string}>, pdf_rows: ?int}
     *
     * @throws MetricRefused where the list behind the number is not for this person
     */
    public function preview(ExportTarget $target, ReportAsk $ask, User $user, string $language): array
    {
        $viewer = ReportViewer::of($user);
        if (! ExportRights::opens($target, $viewer)) {
            throw new ExportRefused(ExportRefused::TARGET);
        }
        $out = [];
        $business = false;
        if ($target->kind === 'list') {
            // The door of the file refuses what the door of the list refuses, with the same reason, before a file is kept.
            $this->query->permit($this->registry->get($target->key), [], $ask->filters, $viewer);
            $business = $this->registry->get($target->key)->clock === 'business';
        } else {
            foreach ($this->panels->of($target, $user)['panels'] as $panel) {
                $spec = $panel['spec'];
                $reason = match (true) {
                    $spec === null => 'needs_update',
                    $spec->live($this->registry) => 'live',
                    $spec->faults($this->registry) !== [] => 'needs_update',
                    ! $viewer->seesPeople && $viewer->scope !== 'Own' && ($this->panels->personal($spec) || isset($ask->filters->chosen['agent'])) => 'restricted',
                    default => null,
                };
                if ($reason !== null) {
                    $out[] = ['title' => $panel['title'], 'reason' => $reason];
                } elseif ($spec !== null) {
                    $business = $business || array_filter($spec->known($this->registry), static fn (Metric $metric): bool => $metric->clock === 'business') !== [];
                }
            }
        }

        return [
            'title' => $this->words->target($target), 'chips' => $this->words->chips($ask, $viewer, $language, $this->local($this->clock->nowUs())), 'business_hours' => $business,
            'scope' => $this->words->scope($viewer, $language), 'left_out' => $out, 'pdf_rows' => $target->kind === 'list' ? ExportContent::PDF_ROWS : null,
        ];
    }

    private function size(int $bytes): string
    {
        return $bytes >= 1_000_000 ? number_format($bytes / 1_000_000, 1).' MB' : max(1, (int) round($bytes / 1000)).' KB';
    }

    private function local(int $us): DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.intdiv($us, 1_000_000)))->setTimezone(new DateTimeZone($this->clock->timezone()));
    }
}
