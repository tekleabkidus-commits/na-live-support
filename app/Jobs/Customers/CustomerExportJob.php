<?php

declare(strict_types=1);

namespace App\Jobs\Customers;

use App\Domain\Conversations\Privacy\CollectFiles;
use App\Domain\Conversations\Realtime\RealtimePusher;
use App\Domain\Customers\Access\ScopedCustomer;
use App\Domain\Privacy\Erasure\ErasurePlanner;
use App\Domain\Privacy\Erasure\ErasureRequests;
use App\Domain\Privacy\SubjectExport\PackageBuilder;
use App\Domain\Privacy\SubjectExport\Subject;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Tenancy\RunsWithinTenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Builds a customer's data package (Doc 08 SEC-04, Doc 17 FR-14).
 *
 * SEC-06 (Doc 03's job semantics): the verdict is re-checked HERE, at generation time: the
 * requester must STILL hold customers.export and the customer must STILL sit inside their
 * customers-module scope (ScopedCustomer, the door's own check). A revocation between click and
 * run produces NO artifact.
 *
 * FS-05 BY CONSTRUCTION: the archive is stored with ONE atomic put at the very end, so a crash
 * leaves NO object, and an absent object can never be signed. The job is idempotent on its
 * exportId: a retry rebuilds from truth and overwrites the same key.
 */
final class CustomerExportJob implements ShouldQueue
{
    use Queueable, RunsWithinTenant;

    public int $tries = 3;

    public int $timeout = 280;

    /** A run that says nothing for this long is dead; another may take over. */
    private const DEAD_AFTER = "interval '10 minutes'";

    public function __construct(
        public readonly string $tenantId,
        public readonly string $exportId,
        public readonly string $customerId,
        public readonly string $requesterId,
    ) {
        $this->onQueue('reports');
    }

    public static function storageKey(string $tenantId, string $exportId): string
    {
        return sprintf('t/%s/exports/customer-%s.zip', $tenantId, $exportId);
    }

    public function handle(): void
    {
        $this->withinTenant($this->tenantId, function (): void {
            if (! $this->claim()) {
                return;
            }
            try {
                $this->export();
            } catch (Throwable $e) {
                $this->row(['status' => 'queued']);
                throw $e; // the queue tries again
            }
        });
    }

    /** One run at a time: the queue hands a slow job out again while it is still at work. */
    private function claim(): bool
    {
        // A job that was queued before this table existed brings its row with it.
        DB::insert('INSERT INTO subject_exports (id, tenant_id, customer_id, requested_by, requested_by_label)
            SELECT ?::uuid, c.tenant_id, c.id, u.id, u.name FROM customers c JOIN users u ON u.id = ?::uuid WHERE c.id = ?::uuid ON CONFLICT DO NOTHING', [$this->exportId, $this->requesterId, $this->customerId]);

        return DB::update("UPDATE subject_exports SET status = 'running', started_at = now(), error_reference = NULL
            WHERE id = ? AND (status = 'queued' OR (status = 'running' AND started_at < now() - ".self::DEAD_AFTER.'))', [$this->exportId]) === 1;
    }

    private function export(): void
    {
        $requester = User::query()->find($this->requesterId);
        if (! $requester instanceof User) {
            $this->refuse('no_permission');

            return;
        }

        // SEC-06: the live re-check, both halves (key + scope), at run time.
        $maps = app(CapabilityMapProvider::class);
        $inScope = app(ScopedCustomer::class)->visible($requester, $this->customerId);
        if (! $maps->mapFor($requester)->allows('customers.export') || ! $inScope) {
            app(RealtimePusher::class)->toUser($this->requesterId, 'customer.export.refused', ['export_id' => $this->exportId]);
            $this->refuse('no_permission');

            return; // no artifact, no URL — the refusal is the outcome
        }
        if (ErasureRequests::stateOf($this->customerId) !== null) {
            $this->withdraw(); // EC-10

            return;
        }

        $family = app(ErasurePlanner::class)->family($this->customerId);
        $subject = new Subject($this->customerId, $family['survivor'] === $this->customerId ? $family['members'] : [$this->customerId], $maps->verdictFor($requester, 'customers.rg_flag.view')->allowed);
        /** @var object{language: string|null, own: string, at: string} $facts */
        $facts = DB::table('customers')->join('tenants', 'tenants.id', '=', 'customers.tenant_id')->where('customers.id', $this->customerId)
            ->first(['customers.language', 'tenants.default_language_code AS own', DB::raw("to_char(now() AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS at")]);
        $language = in_array($facts->language, ['en', 'am'], true) ? $facts->language : (in_array($facts->own, ['en', 'am'], true) ? $facts->own : 'en');

        $locale = App::getLocale();
        App::setLocale($language); // the customer reads it, not whoever asked
        try {
            $watermark = (string) __('customers.export.watermark', ['requester' => $this->requesterId, 'at' => $facts->at]);
            $built = app(PackageBuilder::class)->build($subject, $language, $watermark, ['export_id' => $this->exportId, 'made_at' => $facts->at],
                fn (string $stage) => $this->row(['stage' => $stage]));
        } finally {
            App::setLocale($locale);
        }

        try {
            // FS-05 chaos hook (testing only): die AFTER the build, BEFORE the
            // put — the drill that proves a crash leaves nothing signable.
            if (config()->boolean('customers.export_chaos_kill', false)) {
                throw new RuntimeException('export chaos kill (FS-05 drill)');
            }
            // The row names the file before it exists: a run that dies in between leaves none that nobody finds.
            $this->row(['storage_key' => self::storageKey($this->tenantId, $this->exportId)]);
            $file = fopen($built['path'], 'rb');
            if ($file === false || ! Storage::disk(config()->string('media.disk'))->put(self::storageKey($this->tenantId, $this->exportId), $file)) {
                throw new RuntimeException('the package could not be stored');
            }
            if (is_resource($file)) {
                fclose($file);
            }
        } finally {
            @unlink($built['path']);
        }

        $files = [];
        foreach (CollectFiles::all($subject) as $f) {
            $files[] = ['name' => $f['name'], 'key' => $f['key'], 'bytes' => $f['bytes']];
        }
        $ready = DB::transaction(function () use ($subject, $built, $files): bool {
            // Again, and with the profiles locked: an erasure that was approved during the build is seen
            // here, and one that is being approved now waits and finds the finished package.
            DB::table('customers')->whereIn('id', $subject->customers)->orderBy('id')->sharedLock()->pluck('id');
            if (ErasureRequests::stateOf($this->customerId) !== null) {
                return false;
            }
            $this->row([
                'status' => 'ready', 'stage' => null, 'storage_key' => self::storageKey($this->tenantId, $this->exportId), 'counts' => json_encode($built['counts'], JSON_THROW_ON_ERROR), 'media' => json_encode($files, JSON_THROW_ON_ERROR),
                'manifest' => json_encode($built['manifest'] + ['sha256' => $built['manifest_sha256']], JSON_THROW_ON_ERROR), 'finished_at' => DB::raw('now()'), 'expires_at' => CarbonImmutable::now('UTC')->addHours(config()->integer('audit.exports.expire_hours')),
            ]);
            $audit = app(AuditLogger::class);
            $audit->record('customer.exported', 'customer', $this->customerId, AuditActor::Staff, ['export_id' => $this->exportId], actorId: $this->requesterId);
            $audit->record('subject_export.generated', 'subject_export', $this->exportId, AuditActor::Staff, ['export_id' => $this->exportId, 'counts' => $built['counts'], 'manifest_sha256' => $built['manifest_sha256'], 'customer_id' => $this->customerId], actorId: $this->requesterId);

            return true;
        });
        if (! $ready) {
            $this->withdraw();

            return;
        }
        app(RealtimePusher::class)->toUser($this->requesterId, 'customer.export.ready', ['export_id' => $this->exportId]);
    }

    public function failed(?Throwable $e): void
    {
        $reference = 'E-'.strtoupper(Str::random(8));
        $this->withinTenant($this->tenantId, function () use ($reference): void {
            $this->removeFile();
            $this->refuse($reference);
        });
        logger()->error('a customer export failed', ['metric' => 'privacy.subject_export_failed', 'export_id' => $this->exportId, 'reference' => $reference, 'exception' => $e === null ? null : $e::class, 'error' => $e?->getMessage()]);
    }

    /** EC-10: what is being erased is not copied; a copy that is already there goes. */
    private function withdraw(): void
    {
        $this->removeFile();
        $this->refuse('erased');
    }

    private function removeFile(): void
    {
        Storage::disk(config()->string('media.disk'))->delete(self::storageKey($this->tenantId, $this->exportId));
        $this->row(['storage_key' => null]);
    }

    private function refuse(string $reference): void
    {
        $this->row(['status' => 'failed', 'stage' => null, 'error_reference' => $reference, 'finished_at' => DB::raw('now()')]);
    }

    /** @param array<string, mixed> $values */
    private function row(array $values): void
    {
        DB::table('subject_exports')->where('id', $this->exportId)->update($values);
    }
}
