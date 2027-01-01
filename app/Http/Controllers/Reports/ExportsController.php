<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Domain\Reports\Exports\ExportFiles;
use App\Domain\Reports\Exports\ExportList;
use App\Domain\Reports\Exports\ExportRefused;
use App\Domain\Reports\Exports\ExportRow;
use App\Domain\Reports\Exports\ExportStore;
use App\Domain\Reports\Exports\ExportTarget;
use App\Domain\Reports\Query\MetricRefused;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Support\Cast;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\PageCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Doc 15 FR-16: ask for a file, watch it being made, fetch it. The page and the download are open to everybody who may see
 * reports, because a scheduled file is sent to people who may not export themselves; what they get is decided per file.
 */
final class ExportsController extends Controller
{
    public function __construct(private readonly ExportStore $store, private readonly ExportList $list) {}

    public function index(Request $request, PageCapabilities $capabilities): Response
    {
        $user = $this->user($request);

        return Inertia::render('Reports/Exports', [
            'copy' => __('reports_exports'), 'pages' => __('reports_pages'), 'can' => $capabilities->for($user, 'Reports/Exports'),
            'exports' => $this->list->of($user, app()->getLocale()), 'days' => ExportFiles::DAYS, 'shown' => ExportList::SHOWN, 'file' => Cast::str($request->query('file')),
        ]);
    }

    public function list(Request $request): JsonResponse
    {
        return response()->json(['exports' => $this->list->of($this->user($request), app()->getLocale())]);
    }

    /** What the file will hold: ?kind=&key=&side= and the range and filters of the page. */
    public function preview(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $query */
        $query = $request->query();
        try {
            return response()->json($this->list->preview(ExportTarget::from($query), ReportAsk::from(self::ask($query)), $this->user($request), app()->getLocale()));
        } catch (ExportRefused $e) {
            return $this->refused($e->reason);
        } catch (MetricRefused $e) {
            return ReportsController::refusal($e);
        } catch (InvalidArgumentException $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $e->getMessage());
        }
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $format = Cast::str($request->input('format')) ?? '';
        if (! array_key_exists($format, ExportFiles::MIME)) {
            return $this->refused('format');
        }
        try {
            $target = ExportTarget::from(Cast::map($request->input('target')));
            $ask = ReportAsk::from(self::ask(Cast::map($request->input('ask'))));
            $this->list->preview($target, $ask, $user, app()->getLocale()); // refuses what this person may not open
        } catch (ExportRefused $e) {
            return $this->refused($e->reason);
        } catch (MetricRefused $e) {
            return ReportsController::refusal($e);
        } catch (InvalidArgumentException $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $e->getMessage());
        }

        return $this->shown($this->store->request($user, $target, $format, $ask, ReportViewer::of($user), $this->language($request)), $user, 202);
    }

    /**
     * The same file once more, for what the person may see today. The old row keeps what happened (its frozen scope never
     * changes); `without_people` is the version they are entitled to after losing the right to people's figures (B5-I12).
     */
    public function retry(Request $request, string $export): JsonResponse
    {
        $user = $this->user($request);
        $old = $this->mine($export, $user);
        if ($old === null) {
            return $this->missing();
        }
        if (! $old->ended()) {
            return $this->refused('unfinished');
        }
        try {
            $target = ExportTarget::read($old->target);
            $ask = $old->ask(app(\App\Domain\Reports\Store\ReportClock::class)->timezone());
            $this->list->preview($target, $ask, $user, app()->getLocale());
        } catch (ExportRefused $e) {
            return $this->refused($e->reason);
        } catch (MetricRefused $e) {
            return ReportsController::refusal($e);
        } catch (InvalidArgumentException $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $e->getMessage());
        }
        $viewer = ReportViewer::of($user);
        $without = $request->boolean('without_people');
        if ($without) {
            $viewer = $viewer->unnamed();
        }

        return $this->shown($this->store->request($user, $target, $old->format, $ask, $viewer, $old->language, ['now' => new \DateTimeImmutable(Cast::str($old->params['now'] ?? null) ?? 'now'), 'without_people' => $without]), $user, 202);
    }

    public function cancel(Request $request, string $export): JsonResponse
    {
        $user = $this->user($request);
        $row = $this->mine($export, $user);
        if ($row === null) {
            return $this->missing();
        }
        if (! $this->store->cancel($row, $user)) {
            return $this->refused('finished');
        }

        return $this->shown($row->id, $user);
    }

    /** The file itself, through this door only: owner or recipient, still entitled, still there (SEC-03). */
    public function file(Request $request, string $export, ExportFiles $files): HttpResponse
    {
        $user = $this->user($request);
        $row = $this->store->find($export);
        if ($row === null || $row->state !== 'done' || ! $this->list->mayFetch($row, $user)) {
            return $this->missing();
        }
        $fits = $this->list->fits($row, $user);
        $stream = $fits && $row->there && $row->path !== null ? $files->open($row->path) : null;
        if ($stream === null && ! $request->expectsJson()) {
            return redirect()->route('reports.exports', ['file' => $row->id]); // a click on an old link: the page says it and offers a new one
        }
        if (! $fits) {
            return ProblemDetails::response(ErrorCode::Forbidden, 403, (string) __('reports_exports.refused.narrowed'), extra: ['reason' => 'narrowed']);
        }
        if ($stream === null) {
            return ProblemDetails::response(ErrorCode::ResourceNotFound, 410, (string) __('reports_exports.refused.expired'), extra: ['reason' => 'expired']);
        }
        $name = $row->fileName ?? $row->reference.'.'.$row->format;
        DB::transaction(fn () => $this->store->downloaded($row, $user));

        return new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, array_filter([
            'Content-Type' => ExportFiles::MIME[$row->format] ?? 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, preg_replace('/[^\x20-\x24\x26-\x5B\x5D-\x7E]/', '_', $name) ?? $row->reference),
            'Content-Length' => $row->bytes === null ? null : (string) $row->bytes,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], static fn (?string $value): bool => $value !== null));
    }

    private function mine(string $id, User $user): ?ExportRow
    {
        $row = $this->store->find($id);

        return $row !== null && $row->requestedBy === $user->identifier() && $row->scheduleId === null ? $row : null;
    }

    private function shown(string $id, User $user, int $status = 200): JsonResponse
    {
        $row = $this->store->find($id);

        return $row === null ? $this->missing() : response()->json(['export' => $this->list->one($row, $user, app()->getLocale())], $status);
    }

    private function missing(): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports_exports.refused.not_found'));
    }

    private function refused(string $reason): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __('reports_exports.refused.'.$reason, ['at' => '']), extra: ['reason' => $reason]);
    }

    private function language(Request $request): string
    {
        $chosen = Cast::str($request->input('language'));

        return in_array($chosen, ['en', 'am'], true) ? $chosen : app()->getLocale();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function ask(array $input): array
    {
        return array_intersect_key($input, array_flip(['preset', 'from', 'to', 'compare', 'filters']));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
