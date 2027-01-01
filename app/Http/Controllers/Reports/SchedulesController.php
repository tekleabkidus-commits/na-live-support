<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Domain\Reports\Exports\ExportRefused;
use App\Domain\Reports\Exports\ExportWords;
use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Query\Names;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Schedules\Recipients;
use App\Domain\Reports\Schedules\ScheduleList;
use App\Domain\Reports\Schedules\ScheduleRefused;
use App\Domain\Reports\Schedules\ScheduleRow;
use App\Domain\Reports\Schedules\ScheduleStore;
use App\Domain\Reports\Schedules\ScheduleWriter;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\PageCapabilities;
use Closure;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Doc 15 FR-17: the standing orders of the company. Who may schedule sees all of them, so that a stopped one finds a keeper. */
final class SchedulesController extends Controller
{
    public function __construct(private readonly ScheduleStore $store, private readonly ScheduleWriter $writer, private readonly ScheduleList $list) {}

    public function index(Request $request, PageCapabilities $capabilities, ReportClock $clock, ExportWords $words, ReportBook $book): Response
    {
        $user = $this->user($request);
        $viewer = ReportViewer::of($user);
        $now = $this->store->now()->setTimezone(new DateTimeZone($clock->timezone()));
        /** @var array<string, mixed> $query */
        $query = $request->query();

        return Inertia::render('Reports/Schedules', [
            'copy' => __('reports_exports'), 'pages' => __('reports_pages'), 'can' => $capabilities->for($user, 'Reports/Schedules'),
            'schedules' => $this->list->all($user, app()->getLocale()), 'targets' => $this->list->targets($user), 'zone' => $words->zone($now), 'offset' => $now->format('P'),
            'scope' => $words->scope($viewer, app()->getLocale()),
            'presets' => array_values(array_diff(ReportRange::PRESETS, ['custom'])), // a report that comes every week needs a range that moves
            'dimensions' => array_values(array_filter(ReportBook::FILTERS, static fn (string $dimension): bool => $dimension !== 'agent' || $viewer->seesPeople)),
            'extras' => (object) array_combine(ReportBook::families(), array_map($book->filters(...), ReportBook::families())),
            'draft' => $this->draft($query, $viewer), 'open' => Cast::str($query['schedule'] ?? null),
        ]);
    }

    public function list(Request $request): JsonResponse
    {
        return response()->json(['schedules' => $this->list->all($this->user($request), app()->getLocale())]);
    }

    /** Whom a report can be sent to, and what they normally see: the editor says whose eyes the numbers are for (B5-I09). */
    public function people(Request $request, Recipients $recipients, ExportWords $words): JsonResponse
    {
        $mine = ReportViewer::of($this->user($request));

        return response()->json(['choices' => array_map(static function (array $one) use ($mine, $words): array {
            $reach = $one['reach'];
            unset($one['reach']);

            return $one + ['sees' => $reach !== null && ($reach->scope !== $mine->scope || $reach->departmentIds !== $mine->departmentIds || $reach->teamIds !== $mine->teamIds) ? $words->reach($reach, app()->getLocale()) : null];
        }, $recipients->choices(Cast::str($request->query('q')) ?? ''))]);
    }

    public function history(Request $request, string $schedule): JsonResponse
    {
        return $this->with($schedule, fn (ScheduleRow $row): JsonResponse => response()->json($this->list->history($row, app()->getLocale())));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->guarded(function () use ($request): JsonResponse {
            $id = $this->writer->create($this->user($request), $this->input($request));

            return $this->answer($request, $id, 201);
        });
    }

    public function update(Request $request, string $schedule): JsonResponse
    {
        return $this->with($schedule, function (ScheduleRow $row) use ($request): JsonResponse {
            $this->writer->update($this->user($request), $row, $this->input($request));

            return $this->answer($request, $row->id);
        });
    }

    public function pause(Request $request, string $schedule): JsonResponse
    {
        return $this->with($schedule, function (ScheduleRow $row) use ($request): JsonResponse {
            if (! $this->writer->pause($this->user($request), $row)) {
                throw new ScheduleRefused('state', 'not_active');
            }

            return $this->answer($request, $row->id);
        });
    }

    /** {take: true} = as its new owner, {swap: true} = with the replacement for the retired number */
    public function resume(Request $request, string $schedule): JsonResponse
    {
        return $this->with($schedule, function (ScheduleRow $row) use ($request): JsonResponse {
            $this->writer->resume($this->user($request), $row, $request->boolean('take'), $request->boolean('swap'));

            return $this->answer($request, $row->id);
        });
    }

    public function sendNow(Request $request, string $schedule): JsonResponse
    {
        return $this->with($schedule, function (ScheduleRow $row) use ($request): JsonResponse {
            $gap = Cast::str($request->input('delivery'));
            $this->writer->sendNow($this->user($request), $row, $gap === null ? null : $this->list->dueOf($row, $gap));

            return response()->json($this->list->history($row, app()->getLocale()), 202);
        });
    }

    public function destroy(Request $request, string $schedule): JsonResponse
    {
        return $this->with($schedule, function (ScheduleRow $row) use ($request): JsonResponse {
            $this->writer->delete($this->user($request), $row);

            return response()->json(['ok' => true]);
        });
    }

    /** @param Closure(ScheduleRow): JsonResponse $work */
    private function with(string $id, Closure $work): JsonResponse
    {
        $row = $this->store->find($id);
        if ($row === null) {
            return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports_exports.schedule.refused.not_found'));
        }

        return $this->guarded(static fn (): JsonResponse => $work($row));
    }

    /** @param Closure(): JsonResponse $work */
    private function guarded(Closure $work): JsonResponse
    {
        try {
            return $work();
        } catch (ScheduleRefused $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __('reports_exports.schedule.refused.'.$e->reason), extra: ['field' => $e->field, 'reason' => $e->reason]);
        } catch (ExportRefused $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __('reports_exports.refused.'.$e->reason, ['at' => '']), extra: ['reason' => $e->reason]);
        }
    }

    private function answer(Request $request, string $id, int $status = 200): JsonResponse
    {
        return response()->json(['id' => $id, 'schedules' => $this->list->all($this->user($request), app()->getLocale())], $status);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        return array_intersect_key(Cast::map($request->all()), array_flip(['name', 'target', 'ask', 'format', 'cadence', 'time', 'day', 'recipients']));
    }

    /**
     * "Schedule" on a report page: ?kind=report&key=sla and the range and filters of the page open the editor with them.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|null
     */
    private function draft(array $query, ReportViewer $viewer): ?array
    {
        if (! isset($query['kind'], $query['key'])) {
            return null;
        }
        try {
            $ask = ReportAsk::from(array_intersect_key($query, array_flip(['preset', 'from', 'to', 'compare', 'filters'])));
        } catch (InvalidArgumentException) {
            $ask = ReportAsk::from([]);
        }
        $chosen = [];
        foreach ($ask->filters->chosen as $dimension => $values) {
            foreach (app(Names::class)->chosen($dimension, $values, $viewer, app()->getLocale()) as $id => $name) {
                $chosen[] = ['dimension' => $dimension, 'id' => (string) $id] + $name;
            }
        }

        return ['target' => ['kind' => Cast::str($query['kind']), 'key' => Cast::str($query['key'])], 'ask' => $ask->toArray(), 'chosen' => $chosen];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
