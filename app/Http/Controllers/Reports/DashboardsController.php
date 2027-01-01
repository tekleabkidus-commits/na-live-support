<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Domain\Reports\Dashboards\Board;
use App\Domain\Reports\Dashboards\BoardLayout;
use App\Domain\Reports\Dashboards\BoardOffers;
use App\Domain\Reports\Dashboards\BoardPanels;
use App\Domain\Reports\Dashboards\BoardReader;
use App\Domain\Reports\Dashboards\BoardRefused;
use App\Domain\Reports\Dashboards\BoardStarters;
use App\Domain\Reports\Dashboards\BoardWidget;
use App\Domain\Reports\Dashboards\BoardWriter;
use App\Domain\Reports\Dashboards\ShareHealth;
use App\Domain\Reports\Dashboards\TvConfig;
use App\Domain\Reports\Dashboards\TvScreens;
use App\Domain\Reports\Query\Names;
use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Store\ReportHealth;
use App\Domain\Reports\Support\Cast;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Rbac\DeniedCheckRecorder;
use App\Support\Rbac\PageCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Doc 15 FR-13 … FR-15: a person's own dashboards, those shared with them, and the builder. The page comes without any
 * number; every widget is read for whoever looks, through BoardPanels (US-03).
 */
final class DashboardsController extends Controller
{
    public function __construct(
        private readonly BoardReader $boards,
        private readonly BoardWriter $writer,
        private readonly BoardPanels $panels,
        private readonly ShareHealth $audience,
        private readonly TvScreens $screens,
        private readonly CapabilityMapProvider $maps,
        private readonly PageCapabilities $capabilities,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $teams = array_column($this->boards->shareableTeams(), 'name', 'id');
        $may = $this->maps->mapFor($user);

        return Inertia::render('Reports/Dashboards', $this->base($user, 'Reports/Dashboards') + [
            'boards' => array_map(fn (Board $board): array => $this->card($board, $user, $teams), $this->boards->all($user)),
            'starters' => $may->allows('reports.dashboards.create') ? BoardStarters::offer($may->allows('reports.supervisor.live')) : [],
            'screens' => $this->screens->of($user),
            'tvLife' => TvScreens::LIFE,
        ]);
    }

    /** An empty canvas, or one filled from a ready-made board. Nothing is stored until "Save". */
    public function create(Request $request): Response
    {
        $user = $this->user($request);
        $starter = BoardStarters::get(Cast::str($request->query('from')) ?? '');

        return $this->page($user, null, $starter['name'] ?? '', $starter['widgets'] ?? [], $starter['ask'] ?? ['preset' => 'last_7_days']);
    }

    /**
     * Not behind the `permission:` middleware, and for one reason (EC-05): a person it is shared with who has lost the right
     * to reports gets a page that says so, with nothing on it. Everybody else without the right gets what a stranger gets.
     */
    public function show(Request $request, string $board, DeniedCheckRecorder $denials): HttpResponse
    {
        $user = $this->user($request);
        $found = $this->boards->find($board, $user);
        if ($found === null) {
            return $this->missing();
        }
        $verdict = $this->maps->verdictFor($user, 'reports.view');
        if (! $verdict->allowed) {
            $denials->record(permission: 'reports.view', source: $verdict->source, actorId: $user->identifier());

            return Inertia::render('Reports/Dashboard', [
                'copy' => __('reports_builder'), 'pages' => __('reports_pages'), 'restricted' => ['name' => $found->name, 'owner' => $found->ownerName],
            ])->toResponse($request)->setStatusCode(403);
        }

        return $this->page($user, $found, $found->name, $found->widgets, $found->ask)->toResponse($request);
    }

    /** The numbers of a stored dashboard's widgets for this viewer: ?widgets=a,b and a range. */
    public function panels(Request $request, string $board): JsonResponse
    {
        $user = $this->user($request);
        $found = $this->boards->find($board, $user);
        if ($found === null) {
            return $this->missing();
        }
        /** @var array<string, mixed> $query */
        $query = $request->query();
        try {
            $ask = ReportAsk::from(array_intersect_key($query, array_flip(['preset', 'from', 'to', 'compare', 'filters'])) + $this->kept($found));
        } catch (InvalidArgumentException $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $e->getMessage());
        }
        $wanted = array_filter(explode(',', Cast::str($query['widgets'] ?? null) ?? ''));
        $widgets = $wanted === [] ? $found->widgets : array_values(array_filter($found->widgets, static fn (BoardWidget $widget): bool => in_array($widget->id, $wanted, true)));

        return $this->numbers($widgets, $ask, ReportViewer::of($user), true);
    }

    /**
     * The same for widgets that are only being built, and "as role X" (FR-15): a read, though it comes as a POST. The role
     * lends its limits, never its rights.
     */
    public function preview(Request $request): JsonResponse
    {
        $user = $this->user($request);
        try {
            $ask = ReportAsk::from(Cast::map($request->input('ask')));
        } catch (InvalidArgumentException $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $e->getMessage());
        }
        $viewer = ReportViewer::of($user);
        $as = Cast::str($request->input('as'));
        if ($as === 'wall') {
            $viewer = $viewer->withoutPeople(); // the preview of a wall leaves out what the wall leaves out (B5-D05)
        } elseif ($as !== null) {
            $role = Str::isUuid($as) ? Role::query()->find($as) : null;
            if ($role === null) {
                return $this->missing();
            }
            $viewer = ReportViewer::previewAs($role, $user);
        }

        return $this->numbers(array_slice($this->widgets($request), 0, BoardLayout::WIDGETS), $ask, $viewer, $as === null, $as === 'wall');
    }

    /** What the inspector may offer for a widget as it stands, and the widget made sound after a change (B5-H03). Reads only. */
    public function offer(Request $request, BoardOffers $offers): JsonResponse
    {
        $viewer = ReportViewer::of($this->user($request));
        try {
            $spec = PanelSpec::read(Cast::map($request->input('spec')));
            $spec = $request->boolean('settle') ? $offers->settle($spec, $viewer) : $spec;
        } catch (InvalidArgumentException $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $e->getMessage());
        }

        return response()->json(['spec' => ['options' => (object) $spec->options, 'by' => $spec->by, 'filters' => (object) $spec->filters->toArray()] + $spec->toArray(), 'offer' => $offers->for($spec, $viewer)]);
    }

    /** What the people it would be shared with will see, before it is shared (B5-H07). Reads only. */
    public function audience(Request $request): JsonResponse
    {
        $sharing = Cast::str($request->input('sharing')) ?? 'private';
        $teams = array_values(array_filter(Cast::strings($request->input('team_ids')), Str::isUuid(...)));

        return response()->json(['audience' => $this->audience->of($this->user($request)->identifier(), in_array($sharing, Board::SHARING, true) ? $sharing : 'private', $teams, array_slice($this->widgets($request), 0, BoardLayout::WIDGETS))]);
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $id = $this->writer->create($this->user($request), $this->name($request), $this->widgets($request), Cast::map($request->input('ask')));
        } catch (BoardRefused $e) {
            return $this->refused($request, $e);
        }

        return response()->json(['id' => $id], 201);
    }

    /** Anybody who sees a dashboard and may build one can take a copy and go on from there; the copy is private. */
    public function copy(Request $request, string $board): JsonResponse
    {
        $user = $this->user($request);
        $found = $this->boards->find($board, $user);
        if ($found === null) {
            return $this->missing();
        }
        try {
            $id = $this->writer->create($user, mb_substr((string) __('reports_builder.copy_name', ['name' => $found->name]), 0, 120), $found->widgets, $this->kept($found), $found);
        } catch (BoardRefused $e) {
            return $this->refused($request, $e);
        }

        return response()->json(['id' => $id], 201);
    }

    public function update(Request $request, string $board): JsonResponse
    {
        return $this->change($request, $board, fn (Board $found, User $user, int $version): int => $this->writer->save($found, $user, $version, $this->name($request), $this->widgets($request), Cast::map($request->input('ask'))));
    }

    public function share(Request $request, string $board): JsonResponse
    {
        return $this->change($request, $board, fn (Board $found, User $user, int $version): int => $this->writer->share($found, $user, $version, Cast::str($request->input('sharing')) ?? '', Cast::strings($request->input('team_ids'))));
    }

    public function configureTv(Request $request, string $board): JsonResponse
    {
        return $this->change($request, $board, fn (Board $found, User $user, int $version): int => $this->writer->configureTv($found, $user, $version, Cast::map($request->input('tv'))));
    }

    public function destroy(Request $request, string $board): JsonResponse
    {
        $user = $this->user($request);
        $found = $this->boards->find($board, $user);
        if ($found === null || $found->ownerId !== $user->identifier()) {
            return $this->missing();
        }
        try {
            $this->writer->delete($found, $user);
        } catch (BoardRefused $e) {
            return $this->refused($request, $e);
        }

        return response()->json(['ok' => true]);
    }

    /** @param callable(Board, User, int): int $write */
    private function change(Request $request, string $board, callable $write): JsonResponse
    {
        $user = $this->user($request);
        $found = $this->boards->find($board, $user);
        if ($found === null) {
            return $this->missing();
        }
        if ($found->ownerId !== $user->identifier()) {
            return ProblemDetails::response(ErrorCode::Forbidden, 403, (string) __('reports_builder.refused.not_yours'), extra: ['reason' => 'not_yours']);
        }
        try {
            return response()->json(['id' => $found->id, 'version' => $write($found, $user, $request->integer('version'))]);
        } catch (BoardRefused $e) {
            return $this->refused($request, $e);
        }
    }

    /** @param list<BoardWidget> $widgets */
    private function numbers(array $widgets, ReportAsk $ask, ReportViewer $viewer, bool $inPerson, bool $wall = false): JsonResponse
    {
        return response()->json(['panels' => (object) $this->panels->read($widgets, $ask, $viewer, app()->getLocale(), $inPerson, $wall), 'ask' => $ask->toArray(), 'health' => app(ReportHealth::class)->now()]);
    }

    /**
     * @param  list<BoardWidget>  $widgets
     * @param  array<string, mixed>  $ask
     */
    private function page(User $user, ?Board $board, string $name, array $widgets, array $ask): Response
    {
        $may = $this->maps->mapFor($user);
        $viewer = ReportViewer::of($user);
        $mine = $board === null || $board->ownerId === $user->identifier();
        try {
            $opening = ReportAsk::from($ask + ['preset' => 'last_7_days']);
        } catch (InvalidArgumentException) {
            $opening = ReportAsk::from(['preset' => 'last_7_days']);
        }

        $teams = $this->boards->shareableTeams();
        if (! $mine || ! $may->allows('reports.dashboards.share')) {
            $teams = array_values(array_filter($teams, static fn (array $team): bool => in_array($team['id'], $board->teamIds ?? [], true))); // all of them are for the sharing dialog alone
        }

        return Inertia::render('Reports/Dashboard', $this->base($user, 'Reports/Dashboard') + ($board !== null && $may->allows('reports.export') ? ['exports' => __('reports_exports')] : []) + [
            'board' => [
                'id' => $board?->id, 'name' => $name, 'mine' => $mine, 'owner' => $board === null ? $user->name : $board->ownerName, 'version' => $board->version ?? 0,
                'sharing' => $board->sharing ?? 'private', 'team_ids' => $board->teamIds ?? [], 'updated_at' => $board?->updatedAt,
                'widgets' => array_map(static fn (BoardWidget $widget): array => $widget->toArray(), $widgets),
                'tv' => ($board->tv ?? TvConfig::from([]))->toArray(),
            ],
            'opens' => $opening->toArray(),
            'shareHealth' => $board !== null && $mine && $board->sharing !== 'private' ? $this->audience->of($board->ownerId, $board->sharing, $board->teamIds, $board->widgets) : null,
            'teams' => $teams,
            'roles' => $may->allows('reports.dashboards.create') ? Role::query()->orderBy('name')->get()->map(static fn (Role $role): array => ['id' => $role->identifier(), 'name' => $role->name])->values()->all() : [],
            'grid' => ['columns' => BoardLayout::COLUMNS, 'rows' => BoardLayout::ROWS, 'widgets' => BoardLayout::WIDGETS, 'sizes' => BoardLayout::SIZES, 'types' => PanelSpec::TYPES],
            'names' => (object) $this->filterNames($widgets, $viewer),
            'screens' => $board === null ? [] : $this->screens->of($user, $board->id),
            'tvChoices' => ['rotation' => TvConfig::ROTATION, 'refresh' => TvConfig::REFRESH, 'life' => TvScreens::LIFE, 'pages' => TvConfig::PAGES, 'rows' => TvConfig::PAGE_ROWS],
            'starters' => $board === null && $widgets === [] ? BoardStarters::offer($may->allows('reports.supervisor.live')) : [],
        ]);
    }

    /**
     * The chosen filter values of all widgets with their names, a deleted one marked (EC-11).
     *
     * @param  list<BoardWidget>  $widgets
     * @return array<string, array<string, array{label: string, deleted: bool}>>
     */
    private function filterNames(array $widgets, ReportViewer $viewer): array
    {
        $ids = [];
        foreach ($widgets as $widget) {
            try {
                foreach ($widget->panel()->filters->chosen as $dimension => $values) {
                    $ids[$dimension] = array_values(array_unique([...($ids[$dimension] ?? []), ...$values]));
                }
            } catch (InvalidArgumentException) {
                continue;
            }
        }
        $out = [];
        foreach ($ids as $dimension => $values) {
            $out[$dimension] = app(Names::class)->chosen($dimension, $values, $viewer, app()->getLocale());
        }

        return $out;
    }

    /**
     * @param  array<array-key, string>  $teams
     * @return array<string, mixed>
     */
    private function card(Board $board, User $user, array $teams): array
    {
        $mine = $board->ownerId === $user->identifier();

        return [
            'id' => $board->id, 'name' => $board->name, 'mine' => $mine, 'owner' => $board->ownerName, 'sharing' => $board->sharing, 'version' => $board->version,
            'teams' => array_values(array_intersect_key($teams, array_flip($board->teamIds))),
            'types' => array_values(array_filter(array_map(static fn (BoardWidget $widget): ?string => Cast::str($widget->spec['type'] ?? null), $board->widgets))),
            'updated_at' => $board->updatedAt,
            'shareHealth' => $mine && $board->sharing !== 'private' ? $this->audience->of($board->ownerId, $board->sharing, $board->teamIds, $board->widgets) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function base(User $user, string $page): array
    {
        return [
            'copy' => __('reports_builder'),
            'pages' => __('reports_pages'),
            'charts' => __('reports_charts'),
            'can' => $this->capabilities->for($user, $page),
            'timezone' => app(ReportClock::class)->timezone(),
            'locale' => app()->getLocale(),
            'scope' => ReportViewer::of($user)->scope,
            'presets' => ReportRange::PRESETS,
        ];
    }

    /** @return array<string, mixed> */
    private function kept(Board $board): array
    {
        return $board->opening()->toKeep();
    }

    /** @return list<BoardWidget> */
    private function widgets(Request $request): array
    {
        $input = $request->input('widgets');

        return array_values(array_map(static fn (mixed $widget): BoardWidget => BoardWidget::from(Cast::map($widget)), is_array($input) ? $input : []));
    }

    private function name(Request $request): string
    {
        return Cast::str($request->input('name')) ?? '';
    }

    private function refused(Request $request, BoardRefused $e): JsonResponse
    {
        return ProblemDetails::response($e->reason === 'conflict' ? ErrorCode::OperationRefused : ErrorCode::ValidationFailed, $e->reason === 'conflict' ? 409 : 422, $e->getMessage(),
            extra: ['reason' => $e->reason] + ($e->widgets === [] ? [] : ['widgets' => $e->widgets]) + ($e->version === null ? [] : ['version' => $e->version]));
    }

    private function missing(): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports_builder.refused.not_found'));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
