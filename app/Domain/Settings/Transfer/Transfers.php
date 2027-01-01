<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer;

use App\Domain\Settings\PendingChanges;
use App\Domain\Settings\SettingsCatalog;
use App\Domain\Settings\Transfer\Areas\CalendarsArea;
use App\Domain\Settings\Transfer\Areas\FlagsArea;
use App\Domain\Settings\Transfer\Areas\LanguagesArea;
use App\Domain\Settings\Transfer\Areas\LookArea;
use App\Domain\Settings\Transfer\Areas\NotificationsArea;
use App\Domain\Settings\Transfer\Areas\SettingsArea;
use App\Domain\Settings\Transfer\Areas\TextsArea;
use App\Jobs\Settings\RunImport;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Settings\LocalTime;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Files going out and coming in (Doc 16 FR-13; B6-S15). A file that comes in becomes a list of
 * single changes that can be looked at, ticked and applied; nothing about it is applied, guessed or
 * left out in silence (BR-07). The list is kept, so it can be read from anywhere, a run can go on
 * after it stopped, and everybody can see later what a file did.
 *
 * @phpstan-import-type Content from ConfigFile
 *
 * @phpstan-type Line array{id: string, key: string, label: string, now: string, incoming: string, verdict: string, why: ?string, ticked: bool, outcome: ?string, error: ?string, audit: ?string}
 */
final class Transfers
{
    /** In the order of a run: words and languages before what needs them, calendars before the settings that name one. */
    private const AREAS = [
        'texts' => TextsArea::class, 'languages' => LanguagesArea::class, 'calendars' => CalendarsArea::class, 'settings' => SettingsArea::class,
        'flags' => FlagsArea::class, 'notifications' => NotificationsArea::class, 'look' => LookArea::class,
    ];

    /** The order of the list on the page: the menu's, with the texts beside their languages. */
    private const GROUPS = [...SettingsCatalog::GROUPS, 'texts'];

    public function __construct(
        private readonly ConfigFile $file,
        private readonly Configuration $configuration,
        private readonly CapabilityMapProvider $maps,
        private readonly PendingChanges $pending,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly LocalTime $time,
    ) {}

    public static function area(string $area): Area
    {
        return app(self::AREAS[$area]);
    }

    /** @return array<string, int> what a file made now would hold, for the page */
    public function summary(): array
    {
        $now = $this->configuration->now();

        return [
            'settings' => count($now['settings']), 'look' => $now['look']['version'], 'flags' => count($now['flags']), 'texts' => array_sum(array_map(count(...), $now['texts'])),
            'calendars' => count($now['calendars']), 'holidays' => array_sum(array_map(static fn (array $c): int => is_array($c['holidays']) ? count($c['holidays']) : 0, $now['calendars'])),
            'notifications' => count(self::area('notifications')->items($now)),
            'languages' => count(array_filter($now['languages'], static fn (array $l): bool => $l['on'])),
        ];
    }

    /** @return array{name: string, json: string} */
    public function export(User $by): array
    {
        $content = $this->configuration->now();
        $name = sprintf('%s-config-%s.json', Str::slug($content['workspace']) ?: 'workspace', $this->time->day());
        $counts = array_map(fn (string $area): int => count(self::area($area)->items($content)), array_combine(array_keys(self::AREAS), array_keys(self::AREAS)));
        $json = $this->file->write($content);
        DB::transaction(function () use ($name, $counts, $content, $by): void {
            $id = (string) Str::uuid7();
            DB::table('config_transfers')->insert([
                'id' => $id, 'tenant_id' => $this->context->tenantId(), 'kind' => 'export', 'file_name' => $name, 'source_name' => $content['workspace'],
                'platform_version' => $content['platform'], 'state' => 'downloaded', 'counts' => json_encode($counts, JSON_THROW_ON_ERROR), 'actor_id' => $by->identifier(),
            ]);
            $this->audit->record('config.exported', 'config_transfer', $id, AuditActor::Staff, ['file_name' => $name, 'counts' => $counts], actorId: $by->identifier());
        });

        return ['name' => $name, 'json' => $json];
    }

    /**
     * Reads a file and writes down every change it would make. Nothing else happens.
     *
     * @throws TransferRefused
     */
    public function open(string $json, string $fileName, User $by): string
    {
        $content = $this->file->read($json);
        $now = $this->configuration->now();
        $rights = $this->maps->mapFor($by);
        $rows = [];
        foreach (array_keys(self::AREAS) as $name) {
            $area = self::area($name);
            $here = $area->items($now);
            foreach ($area->items($content) as $key => $incoming) {
                $current = $here[$key] ?? ($name === 'settings' ? $this->configuration->held((string) $key) : null);
                $said = match (true) {
                    ConfigFile::same($current, $incoming) => ['verdict' => 'same', 'code' => null, 'facts' => []],
                    ! $rights->allows($area->right()) => ['verdict' => 'blocked', 'code' => 'no_right', 'facts' => []],
                    default => $area->look((string) $key, $current, $incoming, $content),
                };
                $rows[] = [
                    'area' => $name, 'item_key' => (string) $key, 'current_value' => json_encode(self::light($current), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'incoming_value' => json_encode($said['verdict'] === 'same' ? self::light($incoming) : $incoming, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'verdict' => $said['verdict'], 'verdict_code' => $said['code'], 'verdict_detail' => json_encode((object) $said['facts'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'is_selected' => $said['verdict'] === 'ready',
                ];
            }
        }

        $id = (string) Str::uuid7();
        DB::transaction(function () use ($id, $rows, $content, $fileName, $by): void {
            // One list at a time for one person: the older one was not applied, and a list from last week says what was true last week.
            DB::table('config_transfers')->where('kind', 'import')->where('state', 'reviewing')->where('actor_id', $by->identifier())->update(['state' => 'discarded']);
            DB::table('config_transfers')->insert([
                'id' => $id, 'tenant_id' => $this->context->tenantId(), 'kind' => 'import', 'file_name' => mb_substr($fileName, 0, 160), 'source_name' => mb_substr($content['workspace'], 0, 160),
                'platform_version' => $content['platform'], 'state' => 'reviewing', 'counts' => json_encode(['other' => $content['workspace_id'] !== $this->context->tenantId()], JSON_THROW_ON_ERROR), 'actor_id' => $by->identifier(),
            ]);
            foreach (array_chunk($rows, 300) as $part => $some) {
                DB::table('config_transfer_rows')->insert(array_map(fn (array $row, int $i): array => $row + [
                    'id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'transfer_id' => $id, 'position' => $part * 300 + $i,
                ], $some, array_keys($some)));
            }
        });

        return $id;
    }

    /**
     * The ticked rows, and only they. With four eyes on, the list waits for a second person as a whole.
     *
     * @param  list<string>  $rows
     * @return 'running'|'waiting'
     *
     * @throws TransferRefused
     */
    public function apply(string $id, array $rows, User $by): string
    {
        $transfer = $this->one($id);
        if ($transfer['state'] !== 'reviewing' || $transfer['waits'] !== null) {
            throw new TransferRefused('state');
        }
        $ticked = DB::transaction(static function () use ($id, $rows): int {
            DB::table('config_transfer_rows')->where('transfer_id', $id)->update(['is_selected' => false]);

            return DB::table('config_transfer_rows')->where('transfer_id', $id)->whereIn('id', $rows)->whereIn('verdict', ['ready', 'look'])->update(['is_selected' => true]);
        });
        if ($ticked === 0) {
            throw new TransferRefused('nothing');
        }
        if ($this->pending->needed()) {
            $this->pending->ask('config.import', ['transfer' => $id], ['count' => (string) $ticked, 'file' => $transfer['file']], $by);

            return 'waiting';
        }
        $this->begin($id, $by);

        return 'running';
    }

    /** @throws TransferRefused when it is running already, or was given up */
    public function begin(string $id, User $by, ?string $only = null): void
    {
        $claimed = DB::table('config_transfers')->where('id', $id)->where('kind', 'import')->whereIn('state', ['reviewing', 'stopped', 'finished'])
            ->update(['state' => 'running', 'started_at' => DB::raw('clock_timestamp()'), 'finished_at' => null]);
        if ($claimed !== 1) {
            throw new TransferRefused('state');
        }
        RunImport::dispatch($id, $by->identifier(), $only)->afterCommit();
    }

    /**
     * After a run that stopped: the one that failed once more, or the ones it had not reached.
     *
     * @throws TransferRefused
     */
    public function again(string $id, ?string $row, User $by): void
    {
        $transfer = $this->one($id);
        if (! in_array($transfer['state'], ['stopped', 'finished'], true)) {
            throw new TransferRefused('state');
        }
        $rows = DB::table('config_transfer_rows')->where('transfer_id', $id)->where('is_selected', true);
        if ($row !== null) {
            if ((clone $rows)->where('id', $row)->where('outcome', 'failed')->update(['outcome' => null, 'error' => null]) !== 1) {
                throw new TransferRefused('nothing');
            }
        } elseif (! (clone $rows)->whereNull('outcome')->exists()) {
            throw new TransferRefused('nothing');
        }
        $this->begin($id, $by, $row);
    }

    /** @throws TransferRefused */
    public function discard(string $id): void
    {
        $transfer = $this->one($id);
        if ($transfer['waits'] !== null || DB::table('config_transfers')->where('id', $id)->where('state', 'reviewing')->update(['state' => 'discarded']) !== 1) {
            throw new TransferRefused('state');
        }
    }

    /**
     * @return array{id: string, kind: string, state: string, file: string, source: string, other: bool, by: string, at: string, waits: ?string, counts: array{ticked: int, applied: int, failed: int, waiting: int, unticked: int, ready: int, look: int, same: int, blocked: int}}
     *
     * @throws TransferRefused
     */
    public function one(string $id): array
    {
        $row = DB::table('config_transfers as t')->leftJoin('users as u', 'u.id', '=', 't.actor_id')->where('t.id', $id)
            ->first(['t.id', 't.kind', 't.state', 't.file_name', 't.source_name', 't.counts', 'u.name', DB::raw('coalesce(t.started_at, t.created_at)::text AS at')]);
        if ($row === null) {
            throw new TransferRefused('gone');
        }

        return $this->shape($row, $this->counts([$id])[$id] ?? null);
    }

    /** @return list<array<string, mixed>> the newest first */
    public function recent(int $most = 8): array
    {
        $rows = DB::table('config_transfers as t')->leftJoin('users as u', 'u.id', '=', 't.actor_id')->where('t.state', '<>', 'discarded')->orderByDesc('t.id')->limit($most)
            ->get(['t.id', 't.kind', 't.state', 't.file_name', 't.source_name', 't.counts', 'u.name', DB::raw('coalesce(t.started_at, t.created_at)::text AS at')])->values()->all();
        $counts = $this->counts(array_values(array_map(static fn (object $row): string => Scalar::text($row->id ?? ''), $rows)));

        return array_values(array_map(fn (object $row): array => $this->shape($row, $counts[Scalar::text($row->id ?? '')] ?? null), $rows));
    }

    /** The run a phone shows: the newest that was applied at all. */
    public function lastRun(): ?string
    {
        $id = DB::table('config_transfers')->where('kind', 'import')->whereIn('state', ['running', 'stopped', 'finished'])->orderByDesc('started_at')->value('id');

        return is_string($id) ? $id : null;
    }

    /** @return list<array{group: string, label: string, rows: list<Line>}> every row of the list, by where it belongs */
    public function lines(string $id): array
    {
        $groups = [];
        foreach (DB::table('config_transfer_rows')->where('transfer_id', $id)->orderBy('position')
            ->get(['id', 'area', 'item_key', 'current_value', DB::raw("CASE WHEN area = 'look' AND jsonb_typeof(incoming_value) = 'object' THEN incoming_value #- '{data}' #- '{pixels}' ELSE incoming_value END AS incoming_value"), 'verdict', 'verdict_code', 'verdict_detail', 'is_selected', 'outcome', 'error', 'audit_id']) as $row) {
            $area = self::area(Scalar::text($row->area));
            $key = Scalar::text($row->item_key);
            $groups[$area->group($key)][] = [
                'id' => Scalar::text($row->id), 'key' => $key, 'label' => $area->label($key),
                'now' => $area->say($key, self::value($row->current_value)), 'incoming' => $area->say($key, self::value($row->incoming_value)),
                'verdict' => Scalar::text($row->verdict), 'why' => is_string($row->verdict_code) ? self::why($row->verdict_code, self::value($row->verdict_detail)) : null,
                'ticked' => $row->is_selected === true, 'outcome' => is_string($row->outcome) ? $row->outcome : null, 'error' => is_string($row->error) ? $row->error : null,
                'audit' => is_string($row->audit_id) ? $row->audit_id : null,
            ];
        }
        $out = [];
        foreach (self::GROUPS as $group) {
            if (isset($groups[$group])) {
                $out[] = ['group' => $group, 'label' => (string) __($group === 'texts' ? 'transfer.group_texts' : 'settings.group.'.$group), 'rows' => $groups[$group]];
            }
        }

        return $out;
    }

    private static function why(string $code, mixed $facts): string
    {
        $said = [];
        foreach (is_array($facts) ? $facts : [] as $name => $fact) {
            if (is_string($fact) && $fact !== '') {
                $said[(string) $name] = $fact;
            }
        }

        return $said['sentence'] ?? (string) __('transfer.why.'.$code, $said);
    }

    /** A picture without its content: what the list shows and compares. */
    private static function light(mixed $value): mixed
    {
        return is_array($value) && isset($value['sha256']) ? array_diff_key($value, ['data' => true, 'pixels' => true]) : $value;
    }

    public static function value(mixed $json): mixed
    {
        return is_string($json) ? json_decode($json, true, 64, JSON_THROW_ON_ERROR) : null;
    }

    /**
     * @param  array{ticked: int, applied: int, failed: int, waiting: int, unticked: int, ready: int, look: int, same: int, blocked: int}|null  $counts
     * @return array{id: string, kind: string, state: string, file: string, source: string, other: bool, by: string, at: string, waits: ?string, counts: array{ticked: int, applied: int, failed: int, waiting: int, unticked: int, ready: int, look: int, same: int, blocked: int}}
     */
    private function shape(object $row, ?array $counts): array
    {
        $get = static fn (string $name): string => Scalar::text($row->{$name} ?? '');
        $kept = self::value($row->counts ?? null);
        $waits = $get('state') === 'reviewing' ? DB::table('pending_changes')->where('action', 'config.import')->where('state', 'waiting')->whereRaw("payload->>'transfer' = ?", [$get('id')])->value('id') : null;

        return [
            'id' => $get('id'), 'kind' => $get('kind'), 'state' => $get('state'), 'file' => $get('file_name'), 'source' => $get('source_name'),
            'other' => is_array($kept) && ($kept['other'] ?? false) === true, 'by' => $get('name'), 'at' => $this->time->stamp($get('at')), 'waits' => is_string($waits) ? $waits : null,
            'counts' => $counts ?? ['ticked' => 0, 'applied' => 0, 'failed' => 0, 'waiting' => 0, 'unticked' => 0, 'ready' => 0, 'look' => 0, 'same' => 0, 'blocked' => 0],
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{ticked: int, applied: int, failed: int, waiting: int, unticked: int, ready: int, look: int, same: int, blocked: int}>
     */
    private function counts(array $ids): array
    {
        $out = [];
        foreach (DB::table('config_transfer_rows')->whereIn('transfer_id', $ids)->groupBy('transfer_id')->selectRaw(<<<'SQL'
            transfer_id, count(*) FILTER (WHERE is_selected) AS ticked, count(*) FILTER (WHERE outcome = 'applied') AS applied, count(*) FILTER (WHERE outcome = 'failed') AS failed,
            count(*) FILTER (WHERE is_selected AND outcome IS NULL) AS waiting, count(*) FILTER (WHERE NOT is_selected AND verdict IN ('ready', 'look')) AS unticked,
            count(*) FILTER (WHERE verdict = 'ready') AS ready, count(*) FILTER (WHERE verdict = 'look') AS look, count(*) FILTER (WHERE verdict = 'same') AS same, count(*) FILTER (WHERE verdict = 'blocked') AS blocked
            SQL)->get() as $row) {
            $n = static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0;
            $out[Scalar::text($row->transfer_id)] = [
                'ticked' => $n($row->ticked), 'applied' => $n($row->applied), 'failed' => $n($row->failed), 'waiting' => $n($row->waiting), 'unticked' => $n($row->unticked),
                'ready' => $n($row->ready), 'look' => $n($row->look), 'same' => $n($row->same), 'blocked' => $n($row->blocked),
            ];
        }

        return $out;
    }
}
