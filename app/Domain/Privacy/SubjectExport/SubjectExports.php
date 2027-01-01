<?php

declare(strict_types=1);

namespace App\Domain\Privacy\SubjectExport;

use App\Domain\Conversations\Media\MediaStore;
use App\Domain\Customers\Access\ScopedCustomer;
use App\Domain\Privacy\Erasure\ErasureRefused;
use App\Domain\Privacy\Erasure\ErasureRequests;
use App\Jobs\Customers\CustomerExportJob;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Uid\UuidV7;

/**
 * A customer's data as a package (Doc 17 FR-14). Staff ask for it, fetch it, and hand it over:
 * the system has no way of its own to send it to the customer. Asking, building and fetching are
 * each an audit entry, and only whoever asked can fetch it.
 */
final class SubjectExports
{
    public function __construct(private readonly TenantContext $context, private readonly AuditLogger $audit, private readonly ScopedCustomer $customers) {}

    public function request(User $by, string $customerId): string
    {
        $id = (string) new UuidV7;
        DB::transaction(function () use ($by, $customerId, $id): void {
            DB::table('customers')->where('id', $customerId)->sharedLock()->value('id');
            // EC-10: what is being erased is not copied any more.
            $state = ErasureRequests::stateOf($customerId);
            if ($state !== null) {
                throw ErasureRefused::because('export_'.$state);
            }
            DB::table('subject_exports')->insert(['id' => $id, 'tenant_id' => $this->context->tenantId(), 'customer_id' => $customerId, 'requested_by' => $by->identifier(), 'requested_by_label' => $by->name]);
            $this->audit->record('customer.export_requested', 'customer', $customerId, AuditActor::Staff, ['export_id' => $id], actorId: $by->identifier());
        });
        CustomerExportJob::dispatch($this->context->tenantId(), $id, $customerId, $by->identifier());

        return $id;
    }

    /**
     * Everybody's exports of customers that this person may open, newest first.
     *
     * @return array{items: list<array<string, mixed>>, next: string|null}
     */
    public function list(User $viewer, ?string $cursor): array
    {
        $time = "to_char(subject_exports.%1\$s AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS %1\$s";
        /** @var list<object{id: string, customer_id: string, customer: string|null, requested_by: string, counts: string|null, files: int}> $rows */
        $rows = $this->customers->narrow(DB::table('subject_exports')->join('customers', 'customers.id', '=', 'subject_exports.customer_id'), $viewer, 'subject_exports.customer_id')
            ->when($cursor !== null, static fn ($q) => $q->where('subject_exports.id', '<', $cursor))->orderByDesc('subject_exports.id')->limit(26)
            ->get(['subject_exports.id', 'customer_id', 'customers.display_name AS customer', 'requested_by', 'requested_by_label', 'status', 'stage', 'counts', 'error_reference', DB::raw('coalesce(jsonb_array_length(media), 0) AS files'),
                ...array_map(static fn (string $c) => DB::raw(sprintf($time, $c)), ['created_at', 'finished_at', 'expires_at'])])->all();
        $items = array_map(static function (object $row) use ($viewer): array {
            /** @var array<string, mixed> $item */
            $item = (array) $row;

            return ['counts' => $row->counts === null ? null : json_decode($row->counts, true), 'mine' => $row->requested_by === $viewer->identifier(), 'code' => 'C-'.strtoupper(substr($row->customer_id, -8))] + $item;
        }, array_slice($rows, 0, 25));

        return ['items' => $items, 'next' => count($rows) > 25 ? $rows[24]->id : null];
    }

    /** A link of a few minutes to the package, for whoever asked for it. Null while it is not ready. */
    public function download(User $by, ?string $customerId, string $id): ?string
    {
        $row = $this->own($by, $id, $customerId);
        if ($row->status !== 'ready' || $row->storage_key === null || $row->over || ! Storage::disk(config()->string('media.disk'))->exists($row->storage_key)) {
            return null;
        }
        $this->audit->record('subject_export.downloaded', 'subject_export', $id, AuditActor::Staff, ['export_id' => $id, 'customer_id' => $row->customer_id], actorId: $by->identifier());

        return Storage::disk(config()->string('media.disk'))->temporaryUrl($row->storage_key, CarbonImmutable::now('UTC')->addSeconds(config()->integer('media.signed_url_ttl_seconds')));
    }

    /**
     * Links to the customer's files, made now and good for a quarter of an hour (T-06). They stand
     * under the names that the package uses.
     *
     * @return array{items: list<array{name: string, bytes: int|null, url: string|null}>, next: int|null, minutes: int}
     */
    public function files(User $by, string $id, int $from): array
    {
        $row = $this->own($by, $id);
        if ($row->status !== 'ready' || $row->over) {
            throw new ModelNotFoundException;
        }
        /** @var list<array{name: string, key: string|null, bytes: int|null}> $media */
        $media = json_decode($row->media ?? '[]', true);
        $minutes = config()->integer('audit.privacy.media_link_minutes');
        $store = new MediaStore(app('filesystem'), $this->context, config()->string('media.disk'), config()->boolean('media.sse'), $minutes * 60);
        $items = array_map(static fn (array $f): array => ['name' => $f['name'], 'bytes' => $f['bytes'], 'url' => $f['key'] === null ? null : $store->signedUrl($f['key'], 'clean', $f['name'])], array_slice($media, $from, 50));

        return ['items' => $items, 'next' => count($media) > $from + 50 ? $from + 50 : null, 'minutes' => $minutes];
    }

    /** @return object{status: string, storage_key: string|null, media: string|null, over: bool, customer_id: string} */
    private function own(User $by, string $id, ?string $customerId = null): object
    {
        /** @var object{status: string, storage_key: string|null, media: string|null, over: bool, customer_id: string}|null $row */
        $row = Str::isUuid($id) ? DB::table('subject_exports')->where('id', $id)->where('requested_by', $by->identifier())->when($customerId !== null, static fn ($q) => $q->where('customer_id', $customerId))
            ->first(['status', 'storage_key', 'media', 'customer_id', DB::raw('coalesce(expires_at <= now(), false) AS over')]) : null;
        if ($row === null || ! $this->customers->visible($by, $row->customer_id)) {
            throw $customerId === null ? new ModelNotFoundException : $this->customers->miss($customerId);
        }

        return $row;
    }
}
