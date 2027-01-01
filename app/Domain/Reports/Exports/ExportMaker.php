<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Schedules\ReportDelivery;
use App\Domain\Reports\Store\ReportClock;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * One run of one export. Rights first, at the moment of writing (EC-10); then the numbers; then one put of the whole file.
 * What goes wrong is tried twice more, and then said with a reference (FS-04, B5-I06).
 */
final class ExportMaker
{
    public function __construct(
        private readonly ExportStore $store,
        private readonly ExportRights $rights,
        private readonly ExportContent $content,
        private readonly ExportWords $words,
        private readonly ExportFiles $files,
        private readonly ReportClock $clock,
        private readonly ReportDelivery $delivery,
    ) {}

    /** @return 'done'|'ended'|'again'|'busy' again = try once more a little later; busy = another worker has it */
    public function run(string $id): string
    {
        $export = $this->store->take($id);
        if ($export === null) {
            $now = $this->store->find($id);

            return $now === null || $now->ended() ? 'ended' : 'busy';
        }
        $locale = app()->getLocale();
        app()->setLocale($export->language);
        $file = tempnam(sys_get_temp_dir(), 'report-export-');
        try {
            if ($file === false) {
                throw new RuntimeException('no room for the file');
            }
            $target = ExportTarget::read($export->target);
            $user = User::query()->find($export->requestedBy);
            $user = $user instanceof User ? $user : null;
            $viewer = $this->rights->atRun($user, $export->viewer, $target);
            assert($user instanceof User);
            $ask = $export->ask($this->clock->timezone());
            $content = $this->content->collect($target, $ask, $viewer, $user, $export->language, $export->format, $export->reference, $export->swaps(), $export->attempts >= ExportStore::TRIES,
                function (int $done, int $all) use ($id): void {
                    $this->store->progress($id, 5 + (int) floor($done / max(1, $all) * 65));
                });
            $rows = match ($export->format) {
                'xlsx' => app(XlsxWriter::class)->write($content, $this->words, $file),
                'csv' => app(CsvWriter::class)->write($content, $this->words, $file),
                default => app(PdfWriter::class)->write($content, $this->words, $file),
            };
            if (! $this->store->progress($id, 90)) {
                return 'ended'; // canceled while it was being written
            }
            // Once more, now that it is written: whoever lost a right during the work, or a part of the company, gets no file with it.
            $now = $this->rights->atRun(User::query()->find($export->requestedBy), $export->viewer, $target);
            if (! ExportRights::covers($now, $viewer)) {
                if ($export->attempts >= ExportStore::TRIES) {
                    throw new ExportRefused(ExportRefused::NO_VIEW);
                }
                $this->store->again($id); // once more, with what they may see now

                return 'again';
            }
            $path = $this->files->place($id, $export->format);
            if (! $this->store->place($id, $path)) {
                return 'ended';
            }
            $this->files->keep($path, $file);
            $name = ExportFiles::name($content->title, $ask->range->firstDay(), $ask->range->lastDay(), $export->format);
            if (! $this->end($id, fn (): bool => $this->store->done($id, $viewer, $name, (int) filesize($file), $rows, $content->skipped))) {
                $this->files->drop($path); // somebody stopped it while it was being stored, or an erasure came in between
                if ($export->attempts >= ExportStore::TRIES) {
                    $this->giveUp($export);

                    return 'ended';
                }

                return $this->store->again($id) ? 'again' : 'ended'; // once more, from what is there now
            }

            return 'done';
        } catch (ExportRefused $e) {
            $this->end($id, fn (): bool => $this->store->refused($export, $e->reason));

            return 'ended';
        } catch (Throwable $e) {
            Log::error('reports: an export could not be made', ['metric' => 'reports.export_failed', 'export_id' => $id, 'reference' => $export->reference, 'attempt' => $export->attempts, 'exception' => $e::class, 'error' => $e->getMessage()]);
            if ($export->attempts < ExportStore::TRIES) {
                $this->store->again($id);

                return 'again';
            }
            $this->giveUp($export);

            return 'ended';
        } finally {
            if ($file !== false) {
                @unlink($file);
            }
            app()->setLocale($locale);
        }
    }

    public function giveUp(ExportRow $export): void
    {
        $this->end($export->id, fn (): bool => $this->store->failed($export, 'not_made'));
    }

    /**
     * The end and the word about it are one step, or a file would lie there that nobody was told of. The one who asked hears
     * of it; for a scheduled file its recipients do, or its owner when there is none.
     *
     * @param  Closure(): bool  $mark  false when it had ended already
     */
    private function end(string $id, Closure $mark): bool
    {
        return DB::transaction(function () use ($id, $mark): bool {
            if (! $mark()) {
                return false;
            }
            $export = $this->store->find($id);
            if ($export !== null) {
                $this->delivery->exportEnded($export);
            }

            return true;
        });
    }
}
