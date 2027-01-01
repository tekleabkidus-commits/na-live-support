<?php

declare(strict_types=1);

namespace App\Jobs\Audit;

use App\Domain\Audit\Chain\ChainVerifier;
use App\Domain\Audit\Chain\MismatchAlarm;
use App\Domain\Audit\Exports\AuditExportBuilder;
use App\Domain\Audit\Exports\AuditExports;
use App\Domain\Audit\Reading\AccessCounter;
use App\Domain\Audit\Reading\EntryFilters;
use App\Domain\Audit\Reading\Reader;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\RunsWithinTenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Builds one export of the audit log (Doc 17 FR-17). The right to export is asked again when the
 * job runs (Doc 03 SEC-06). The package is stored with one write at the end, so half a package
 * can never be fetched, and a retry begins again and overwrites it.
 *
 * @phpstan-import-type Filters from EntryFilters
 */
final class RunAuditExport implements ShouldQueue
{
    use Queueable, RunsWithinTenant;

    /** The longest range that one verification report covers. */
    private const MAX_DAYS = 400;

    public int $tries = 3;

    public int $timeout = 840;

    /** A run that says nothing for this long is dead; another may take over (exports:tidy says so after it). */
    private const DEAD_AFTER = "interval '15 minutes'";

    public function __construct(public readonly string $tenantId, public readonly string $exportId)
    {
        $this->onQueue('reports');
    }

    public function handle(ChainVerifier $verifier, AuditExportBuilder $builder, AuditLogger $audit, AccessCounter $counter, MismatchAlarm $alarm): void
    {
        try {
            $this->build($verifier, $builder, $audit, $counter, $alarm);
        } catch (Throwable $e) {
            $this->withinTenant($this->tenantId, fn () => DB::table('audit_exports')->where('id', $this->exportId)->where('status', 'running')->update(['status' => 'queued']));
            throw $e; // the queue tries again
        }
    }

    private function build(ChainVerifier $verifier, AuditExportBuilder $builder, AuditLogger $audit, AccessCounter $counter, MismatchAlarm $alarm): void
    {
        /** @var object{requested_by: string, requested_by_label: string, source: string, formats: string, params: string, with_verification: bool, first_day: string|null, last_day: string|null, language: string, stamp: string}|null $export */
        $export = $this->withinTenant($this->tenantId, function (): ?object {
            // One run at a time: the queue hands a slow job out again while it is still at work.
            $claimed = DB::update("UPDATE audit_exports SET status = 'running', started_at = now(), error_reference = NULL
                WHERE id = ? AND (status = 'queued' OR (status = 'running' AND started_at < now() - ".self::DEAD_AFTER.'))', [$this->exportId]);
            if ($claimed === 0) {
                return null;
            }
            $row = DB::table('audit_exports')->where('id', $this->exportId)
                ->first(['requested_by', 'requested_by_label', 'source', 'formats', 'params', 'with_verification',
                    DB::raw("(SELECT (min(occurred_at) AT TIME ZONE 'UTC')::date::text FROM audit_log) AS first_day"), DB::raw("((now() AT TIME ZONE 'UTC')::date - 1)::text AS last_day"),
                    DB::raw('(SELECT default_language_code FROM tenants WHERE id = audit_exports.tenant_id) AS language'), DB::raw("to_char(now() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') || ' UTC' AS stamp")]);

            return $row instanceof \stdClass ? $row : null;
        });
        if ($export === null) {
            return;
        }
        /** @var array{filters: Filters, investigation?: array{id: string, name: string}} $params */
        $params = json_decode($export->params, true);
        $filters = $params['filters'];

        // The check reads as the platform and must therefore run before a company is bound.
        $verification = $unchecked = null;
        if ($export->with_verification) {
            $to = min($filters['to'] ?? '9999', (string) $export->last_day);
            $asked = max($filters['from'] ?? '', (string) $export->first_day);
            $from = max($asked, CarbonImmutable::parse($to, 'UTC')->subDays(self::MAX_DAYS - 1)->toDateString());
            $verification = $from <= $to ? $verifier->verify($this->tenantId, $from, $to, 'export') : null;
            if ($verification !== null) {
                $alarm->raiseIfBroken($verification);
                $unchecked = $from > $asked ? ['from' => $asked, 'before' => $from] : null;
            }
        }

        $this->withinTenant($this->tenantId, function () use ($export, $params, $filters, $verification, $unchecked, $builder, $audit, $counter): void {
            $user = User::query()->find($export->requested_by);
            $reader = $user instanceof User ? Reader::of($user) : null;
            if ($user === null || $reader === null || ! $reader->export || ! $reader->all || $user->getAttribute('disabled_at') !== null) {
                $this->markFailed('no_permission');

                return;
            }
            $locale = App::getLocale();
            App::setLocale(is_string($user->getAttribute('locale')) ? $user->getAttribute('locale') : $export->language);
            try {
                $watermark = (string) __('audit.export.watermark', ['name' => $export->requested_by_label, 'at' => $export->stamp, 'id' => $this->exportId]);
                $about = ['export_id' => $this->exportId, 'source' => $export->source, 'requested_by' => $export->requested_by_label, 'made_at' => $export->stamp]
                    + (isset($params['investigation']) ? ['investigation' => $params['investigation']['name']] : [])
                    + ($verification === null ? [] : ['chain' => $verification['status']])
                    + ($unchecked === null ? [] : ['days_not_checked' => $unchecked]);
                /** @var list<string> $formats */
                $formats = json_decode($export->formats, true);
                $built = $builder->build($reader, $filters, $formats, $verification, $about, $watermark, App::getLocale(), $export->source !== 'verification');
            } finally {
                App::setLocale($locale);
            }

            $key = AuditExports::storageKey($this->tenantId, $this->exportId);
            self::store($key, $built['path']);
            DB::transaction(function () use ($export, $params, $built, $key, $audit, $counter): void {
                DB::table('audit_exports')->where('id', $this->exportId)->update([
                    'status' => 'ready', 'entry_count' => $built['entries'], 'storage_key' => $key, 'manifest' => json_encode($built['manifest'] + ['sha256' => $built['manifest_sha256']], JSON_THROW_ON_ERROR),
                    'finished_at' => DB::raw('now()'), 'expires_at' => CarbonImmutable::now('UTC')->addHours(config()->integer('audit.exports.expire_hours')),
                ]);
                $audit->record('audit.exported', 'audit_export', $this->exportId, AuditActor::Staff, [
                    'export_id' => $this->exportId, 'source' => $export->source, 'params' => $params, 'entry_count' => $built['entries'], 'manifest_sha256' => $built['manifest_sha256'],
                ], actorId: $export->requested_by);
                $counter->count($export->requested_by, $built['high'], null);
            });
        });
    }

    private static function store(string $key, string $path): void
    {
        $file = fopen($path, 'rb');
        try {
            if ($file === false || ! AuditExports::disk()->put($key, $file)) {
                throw new RuntimeException('the package could not be stored');
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            @unlink($path);
        }
    }

    public function failed(?Throwable $e): void
    {
        $this->withinTenant($this->tenantId, fn () => $this->markFailed('E-'.strtoupper(Str::random(8)), $e));
    }

    private function markFailed(string $reference, ?Throwable $e = null): void
    {
        DB::table('audit_exports')->where('id', $this->exportId)->update(['status' => 'failed', 'error_reference' => $reference, 'finished_at' => DB::raw('now()')]);
        if ($e !== null) {
            logger()->error('an audit export failed', ['metric' => 'audit.export_failed', 'export_id' => $this->exportId, 'reference' => $reference, 'exception' => $e::class, 'error' => $e->getMessage()]);
        }
    }
}
