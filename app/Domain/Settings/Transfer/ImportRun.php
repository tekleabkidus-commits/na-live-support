<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer;

use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The ticked rows of one list, one after another (Doc 16 FR-13, FS-04). Each is a change of its own
 * with its own entry in the audit log. The first one that fails stops the run; what was applied
 * stays, because these are separate settings and not one transaction, and the page says so.
 *
 * It runs as the person who applied the list. Rights are asked for again for every row, and a value
 * that somebody changed after the list was made is not written over without a word.
 */
final class ImportRun
{
    public function __construct(
        private readonly Configuration $configuration,
        private readonly CapabilityMapProvider $maps,
        private readonly Transfers $transfers,
        private readonly AuditLogger $audit,
        private readonly EventPublisher $events,
        private readonly TenantContext $context,
    ) {}

    /** @return bool is it over? False: the time is up and there is more to do */
    public function go(string $transferId, User $by, ?string $only, float $seconds): bool
    {
        if (DB::table('config_transfers')->where('id', $transferId)->value('state') !== 'running') {
            return true;
        }
        $until = microtime(true) + $seconds;
        $now = $this->configuration->now();
        $here = [];
        $rows = DB::table('config_transfer_rows')->where('transfer_id', $transferId)->where('is_selected', true)->whereNull('outcome')
            ->when($only !== null, static fn ($q) => $q->where('id', $only))->orderBy('position')->pluck('area', 'id');
        foreach ($rows as $id => $name) {
            if (microtime(true) >= $until) {
                return false;
            }
            $name = Scalar::text($name);
            $here[$name] ??= Transfers::area($name)->items($now);
            // Pressed once more after it failed: the person has read what stands there now.
            if (! $this->row((string) $id, $by, $only === null ? $here[$name] : null)) {
                break;
            }
        }
        $this->close($transferId, $by);

        return true;
    }

    /** What is left of a run that broke off: it stands as stopped, and can go on from there. */
    public function close(string $transferId, User $by): void
    {
        $counts = $this->transfers->one($transferId)['counts'];
        DB::transaction(function () use ($transferId, $by, $counts): void {
            $closed = DB::table('config_transfers')->where('id', $transferId)->where('state', 'running')
                ->update(['state' => $counts['waiting'] > 0 ? 'stopped' : 'finished', 'finished_at' => DB::raw('clock_timestamp()')]);
            if ($closed !== 1) {
                return;
            }
            $file = DB::table('config_transfers')->where('id', $transferId)->first(['file_name', 'source_name']);
            $this->audit->record('config.imported', 'config_transfer', $transferId, AuditActor::Staff, [
                'file_name' => $file->file_name ?? null, 'source' => $file->source_name ?? null,
                'counts' => ['applied' => $counts['applied'], 'failed' => $counts['failed'], 'not_attempted' => $counts['waiting']],
            ], actorId: $by->identifier());
            $this->events->publish('config.imported', ['tenant_id' => $this->context->tenantId(), 'transfer_id' => $transferId, 'applied' => $counts['applied'], 'failed' => $counts['failed']]);
        });
    }

    /** @param array<string, mixed>|null $here what the values were when this run began; null: do not compare */
    private function row(string $id, User $by, ?array $here): bool
    {
        /** @var object{area: string, item_key: string, current_value: ?string, incoming_value: ?string, verdict_detail: string}|null $row */
        $row = DB::table('config_transfer_rows')->where('id', $id)->whereNull('outcome')->first(['area', 'item_key', 'current_value', 'incoming_value', 'verdict_detail']);
        if ($row === null) {
            return true; // the job came twice, and the first one did it
        }
        $area = Transfers::area($row->area);
        $before = AuditLogger::last();
        try {
            if (! $this->maps->mapFor($by)->allows($area->right())) {
                throw new RowRefused((string) __('transfer.why.no_right'));
            }
            if ($here !== null && ! ConfigFile::same($here[$row->item_key] ?? null, Transfers::value($row->current_value))) {
                throw new RowRefused((string) __('transfer.moved', ['value' => $area->say($row->item_key, $here[$row->item_key] ?? null)]));
            }
            /** @var array<string, mixed> $facts */
            $facts = (array) Transfers::value($row->verdict_detail);
            $area->apply($row->item_key, Transfers::value($row->incoming_value), $facts, $by);
        } catch (Throwable $e) {
            if (! $e instanceof RowRefused) {
                Log::error('a row of a configuration file could not be applied', ['row' => $id, 'area' => $row->area, 'key' => $row->item_key, 'exception' => $e::class, 'message' => $e->getMessage()]);
            }
            DB::table('config_transfer_rows')->where('id', $id)->update(['outcome' => 'failed', 'error' => $e instanceof RowRefused ? $e->getMessage() : (string) __('transfer.broke')]);

            return false;
        }
        $entry = AuditLogger::last();
        DB::table('config_transfer_rows')->where('id', $id)->update([
            'outcome' => 'applied', 'applied_at' => DB::raw('clock_timestamp()'), 'audit_id' => $entry === $before ? null : $entry,
        ]);

        return true;
    }
}
