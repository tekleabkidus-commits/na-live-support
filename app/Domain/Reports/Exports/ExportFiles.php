<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Where finished files lie: the private disk of generated files, under the company's own prefix, for a week. */
final class ExportFiles
{
    public const DAYS = 7;

    public const MIME = [
        'pdf' => 'application/pdf',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'csv' => 'text/csv; charset=UTF-8',
    ];

    public function __construct(private readonly TenantContext $context) {}

    public function place(string $exportId, string $format): string
    {
        return sprintf('t/%s/exports/report-%s.%s', $this->context->tenantId(), $exportId, $format);
    }

    /** One put of the whole file at the end: a run that dies before it leaves nothing that could be fetched. */
    public function keep(string $key, string $local): void
    {
        $stream = fopen($local, 'rb');
        if ($stream === false || $this->disk()->put($key, $stream) === false) {
            throw new RuntimeException('the finished file could not be stored');
        }
        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    public function drop(string $key): void
    {
        $this->disk()->delete($key);
    }

    /** @return resource|null */
    public function open(string $key)
    {
        return $this->disk()->exists($key) ? $this->disk()->readStream($key) : null;
    }

    /**
     * Files whose week is over are deleted; what was asked and by whom stays in the list. So is a file whose export did not end
     * well: an hour later no worker can be storing it any more.
     */
    public function prune(): int
    {
        $n = 0;
        /** @var object{id: string, path: string} $row */
        foreach (DB::select("SELECT id, path FROM report_exports WHERE tenant_id = ? AND path IS NOT NULL
                 AND (expires_at <= clock_timestamp() OR (state IN ('canceled', 'failed', 'refused') AND finished_at <= clock_timestamp() - interval '1 hour')) ORDER BY expires_at LIMIT 1000", [$this->context->tenantId()]) as $row) {
            if (! $this->disk()->exists($row->path) || $this->disk()->delete($row->path)) {
                DB::update('UPDATE report_exports SET path = NULL WHERE tenant_id = ? AND id = ?', [$this->context->tenantId(), $row->id]);
                $n++;
            }
        }

        return $n;
    }

    /** "Agent report 2025-07-01 – 2025-07-31.pdf": letters of any script, nothing a path or a header could trip over. */
    public static function name(string $title, string $first, string $last, string $format): string
    {
        $safe = trim((string) preg_replace('/[^\p{L}\p{M}\p{N} ()_,.\-]+/u', ' ', $title), ' .');
        $safe = trim((string) preg_replace('/\s+/u', ' ', $safe));

        return mb_substr($safe === '' ? 'report' : $safe, 0, 90).' '.($first === $last ? $first : $first.' - '.$last).'.'.$format;
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config()->string('media.disk'));
    }
}
