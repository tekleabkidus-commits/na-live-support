<?php

declare(strict_types=1);

namespace App\Domain\Audit\Exports;

use App\Domain\Audit\Investigations\Investigations;
use App\Domain\Audit\Reading\EntryFilters;
use App\Domain\Audit\Reading\Reader;
use App\Jobs\Audit\RunAuditExport;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Exports of the audit log (Doc 17 FR-17): asked for here, built by a job, fetched here. Asking,
 * building and downloading are each a high-visibility entry of their own (BR-02).
 */
final class AuditExports
{
    public function __construct(private readonly TenantContext $context, private readonly AuditLogger $audit, private readonly Investigations $investigations) {}

    /**
     * @param  array{source: string, formats: list<string>, filters?: array<string, mixed>, investigation?: string, with_verification?: bool}  $request
     */
    public function request(Reader $reader, array $request): string
    {
        $params = ['filters' => EntryFilters::from($request['filters'] ?? [])];
        if ($request['source'] === 'investigation') {
            $opened = $this->investigations->open($reader, $request['investigation'] ?? '');
            $params = ['filters' => $opened['filters'], 'investigation' => ['id' => $opened['id'], 'name' => $opened['name']]];
        }
        $id = (string) Str::uuid7();
        DB::transaction(function () use ($id, $reader, $request, $params): void {
            DB::table('audit_exports')->insert([
                'id' => $id, 'tenant_id' => $this->context->tenantId(), 'requested_by' => $reader->user->identifier(), 'requested_by_label' => $reader->user->name,
                'source' => $request['source'], 'formats' => json_encode($request['formats'], JSON_THROW_ON_ERROR), 'params' => json_encode($params, JSON_THROW_ON_ERROR),
                'with_verification' => $request['source'] === 'verification' || ($request['with_verification'] ?? false),
            ]);
            $this->audit->record('audit.export_requested', 'audit_export', $id, AuditActor::Staff, ['export_id' => $id, 'source' => $request['source'], 'formats' => $request['formats'], 'params' => $params], actorId: $reader->user->identifier());
        });
        RunAuditExport::dispatch($this->context->tenantId(), $id);

        return $id;
    }

    /**
     * @return array{items: list<array<string, mixed>>, next: string|null} everybody's, newest first: who took what out is itself a question
     */
    public function list(Reader $reader, ?string $cursor): array
    {
        /** @var list<object{id: string}> $rows */
        $rows = DB::table('audit_exports')->when($cursor !== null, fn ($q) => $q->where('id', '<', $cursor))->orderByDesc('id')->limit(26)
            ->get(['id', 'requested_by', 'requested_by_label', 'source', 'formats', 'params', 'with_verification', 'status', 'entry_count', 'manifest', 'error_reference',
                DB::raw("to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at"), DB::raw("to_char(expires_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS expires_at")])->all();
        $items = array_map(static function (object $row) use ($reader): array {
            /** @var array<string, mixed> $item */
            $item = (array) $row;
            foreach (['formats', 'params', 'manifest'] as $json) {
                $item[$json] = is_string($item[$json]) ? json_decode($item[$json], true) : null;
            }
            if (! $reader->rg && $item['requested_by'] !== $reader->user->identifier()) {
                // Somebody else's number may count entries that this person may not know of.
                $item['entry_count'] = null;
                $item['params'] = $reader->mayKnow((array) data_get($item, 'params.filters')) ? $item['params'] : null;
            }

            return $item;
        }, array_slice($rows, 0, 25));

        return ['items' => $items, 'next' => count($rows) > 25 ? $rows[24]->id : null];
    }

    /** A link of a few minutes, for the person who asked for the export only. */
    public function download(Reader $reader, string $id): string
    {
        /** @var object{storage_key: string}|null $row */
        $row = Str::isUuid($id) ? DB::table('audit_exports')->where('id', $id)->where('requested_by', $reader->user->identifier())->where('status', 'ready')->where('expires_at', '>', DB::raw('now()'))->first(['storage_key']) : null;
        if ($row === null || ! self::disk()->exists($row->storage_key)) {
            throw new ModelNotFoundException;
        }
        $this->audit->record('audit.export_downloaded', 'audit_export', $id, AuditActor::Staff, ['export_id' => $id], actorId: $reader->user->identifier());

        return self::disk()->temporaryUrl($row->storage_key, CarbonImmutable::now('UTC')->addMinutes(config()->integer('audit.exports.link_minutes')));
    }

    public static function storageKey(string $tenantId, string $id): string
    {
        return "t/{$tenantId}/exports/audit-{$id}.zip";
    }

    public static function disk(): Filesystem&\Illuminate\Contracts\Filesystem\Cloud
    {
        /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
        $disk = Storage::disk(config()->string('media.disk'));

        return $disk;
    }
}
