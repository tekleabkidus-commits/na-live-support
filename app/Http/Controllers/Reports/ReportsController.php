<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Pages\ReportFeed;
use App\Domain\Reports\Query\DrillDown;
use App\Domain\Reports\Query\FormulaCard;
use App\Domain\Reports\Query\MetricRefused;
use App\Domain\Reports\Query\Names;
use App\Domain\Reports\Query\PanelReader;
use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\Dimensions;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Registry\MetricUnknown;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Store\ReportHealth;
use App\Domain\Reports\Support\Cast;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\PageCapabilities;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Doc 15 FR-07 … FR-09: the report pages. A page is drawn at once from its definition; the numbers come panel by panel
 * from the doors below, so a slow or broken one keeps nobody waiting (FS-05). No formula lives here (BR-01).
 */
final class ReportsController extends Controller
{
    public function __construct(
        private readonly ReportBook $book,
        private readonly PanelReader $panels,
        private readonly PageCapabilities $capabilities,
        private readonly TenantContext $context,
    ) {}

    public function home(Request $request): Response
    {
        return Inertia::render('Reports/Home', $this->base($request, 'Reports/Home') + [
            'families' => array_values(array_filter(ReportBook::families(), fn (string $family): bool => $family !== 'platform' || $this->viewer($request)->seesAll())),
            'kept' => $this->kept($this->user($request)),
        ]);
    }

    public function show(Request $request, string $family): Response|JsonResponse
    {
        if (! ReportBook::has($family) || ($family === 'platform' && ! $this->viewer($request)->seesAll())) {
            return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports.not_found'));
        }
        $user = $this->user($request);
        $viewer = $this->viewer($request);
        $asked = $request->query();
        try {
            $ask = $asked !== [] ? ReportAsk::from($this->input($request)) : $this->remembered($user, $family);
        } catch (InvalidArgumentException) {
            $ask = $this->remembered($user, $family); // an old or broken link still opens the report
        }
        $this->opened($user, $family);
        $words = ($this->capabilities->for($user, 'Reports/Family')['reports.export'] ?? false) ? ['exports' => __('reports_exports')] : [];

        return Inertia::render('Reports/Family', $this->base($request, 'Reports/Family') + $words + [
            'family' => $family,
            'viewer' => $user->name, // who printed it (B5-I)
            'ask' => $ask->toArray(),
            'filters' => array_values(array_filter($this->book->bar($family), static fn (string $dimension): bool => $dimension !== 'agent' || $viewer->seesPeople)),
            'own_filters' => $this->book->filters($family),
            'chosen' => $this->chosen($ask, $viewer),
            'kpis' => array_map(fn (PanelSpec $spec): array => $spec->toArray() + ['named' => $this->panels->named($spec)], $this->book->kpis($family)),
            'panels' => array_map(static fn (array $panel): array => ['role' => $panel['role']] + $panel['spec']->toArray(), $this->book->panels($family)),
            'pinned' => DB::table('report_preferences')->where('user_id', $user->identifier())->where('report', $family)->where('pinned', true)->exists(),
        ]);
    }

    /** The numbers of some panels of a page: ?panels=a,b — or all of them. */
    public function panels(Request $request, string $family): JsonResponse
    {
        if (! ReportBook::has($family)) {
            return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports.not_found'));
        }
        try {
            $ask = ReportAsk::from($this->input($request));
        } catch (InvalidArgumentException $e) {
            return $this->refused($e);
        }
        $names = array_filter(explode(',', Cast::str($request->query('panels')) ?? ''));
        if ($names === []) {
            $names = [...array_keys($this->book->kpis($family)), ...array_keys($this->book->panels($family))];
        }
        $viewer = $this->viewer($request);
        $out = [];
        foreach (array_slice($names, 0, 30) as $name) {
            $spec = $this->book->panel($family, $name);
            if ($spec !== null) {
                $out[$name] = $this->panels->read($spec, $ask->range, $ask->filters, $viewer, app()->getLocale(), $ask->compare);
            }
        }

        return response()->json(['panels' => (object) $out, 'ask' => $ask->toArray(), 'grain' => $ask->range->grain(), 'before' => $ask->range->compared($ask->compare, $ask->range->end)?->toArray(), 'health' => app(ReportHealth::class)->now()]);
    }

    /** One panel somebody describes: a widget of a dashboard, or one being built. A read, though it comes as a POST. */
    public function panel(Request $request): JsonResponse
    {
        $given = Cast::map($request->input('spec'));
        try {
            $spec = $given === [] ? throw new InvalidArgumentException('a panel is described in "spec"') : PanelSpec::read($given);
            $ask = ReportAsk::from(Cast::map($request->input('ask')));
        } catch (InvalidArgumentException $e) {
            return $this->refused($e);
        }

        return response()->json(['panel' => $this->panels->read($spec, $ask->range, $ask->filters, $this->viewer($request), app()->getLocale())]);
    }

    /** The headline of every family for the home page: one number and its line, last 7 days against the 7 before. */
    public function cards(Request $request): JsonResponse
    {
        $ask = ReportAsk::from(['preset' => 'last_7_days', 'compare' => 'previous']);
        $viewer = $this->viewer($request);
        $only = Cast::str($request->query('family'));
        $registry = app(MetricRegistry::class);
        $out = [];
        foreach (ReportBook::families() as $family) {
            if (($only !== null && $only !== $family) || ($family === 'platform' && ! $viewer->seesAll())) {
                continue;
            }
            $key = $this->book->headline($family);
            $spec = PanelSpec::read(['type' => 'kpi_card', 'metrics' => [$key, ...($registry->find($key)->companions ?? [])]]);
            $out[$family] = $this->panels->read($spec, $ask->range, $ask->filters, $viewer, app()->getLocale(), $ask->compare);
        }

        return response()->json(['cards' => (object) $out, 'health' => app(ReportHealth::class)->now()]);
    }

    public function feed(Request $request, ReportFeed $feed): JsonResponse
    {
        return response()->json($feed->for($this->user($request)));
    }

    public function health(ReportHealth $health): JsonResponse
    {
        return response()->json($health->now());
    }

    /** What a filter can be set to. */
    public function choices(Request $request, string $dimension, Names $names): JsonResponse
    {
        if (! Dimensions::known($dimension)) {
            return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports.not_found'));
        }

        return response()->json(['choices' => $names->choices($dimension, $this->viewer($request), app()->getLocale(), Cast::str($request->query('q')))]);
    }

    /** FR-08: the list behind a number. ?metric=…&side=value|of|per and the same range and filters. */
    public function list(Request $request, DrillDown $lists): JsonResponse
    {
        $key = Cast::str($request->query('metric')) ?? '';
        $side = Cast::str($request->query('side'));
        try {
            $ask = ReportAsk::from($this->input($request));
            $page = $lists->page($key, in_array($side, ['of', 'per'], true) ? $side : 'value', $ask->range, $ask->filters, $this->viewer($request), $this->user($request), app()->getLocale(), Cast::str($request->query('cursor')));
        } catch (MetricUnknown) {
            return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports.not_found'));
        } catch (InvalidArgumentException $e) {
            return $this->refused($e);
        } catch (MetricRefused $e) {
            return self::refusal($e);
        }

        return response()->json($page + ['ask' => $ask->toArray(), 'chosen' => $this->chosen($ask, $this->viewer($request))]);
    }

    /** The whole dictionary, for the builder's search (FR-13) and for anybody who wants to read it (FR-03). */
    public function dictionary(Request $request, MetricRegistry $registry, FormulaCard $formula): JsonResponse
    {
        $viewer = $this->viewer($request);
        $out = [];
        foreach ($registry->working() as $metric) {
            if ($metric->deprecated()) {
                continue;
            }
            $out[] = $formula->of($metric) + ['family' => $metric->family, 'of_op' => $metric->of->op, 'daily' => $metric->daily, 'splits' => $metric->splits, 'needs_people' => $metric->privacy === 'per_agent', 'company_only' => in_array('company_wide', $metric->notes, true) && ! $viewer->seesAll()];
        }

        return response()->json(['metrics' => $out]);
    }

    /** The filter bar remembers what each person chose, per report (B5-S05 F09). The person's own notes: nothing to audit. */
    public function remember(Request $request, string $report): JsonResponse
    {
        if (! ReportBook::has($report)) {
            return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports.not_found'));
        }
        $kept = null;
        try {
            if ($request->has('ask')) {
                $kept = ReportAsk::from(Cast::map($request->input('ask')))->toKeep();
            }
        } catch (InvalidArgumentException $e) {
            return $this->refused($e);
        }
        $pinned = $request->has('pinned') ? $request->boolean('pinned') : null;
        DB::statement('INSERT INTO report_preferences (id, tenant_id, user_id, report, filters, pinned) VALUES (?, ?, ?, ?, coalesce(?::jsonb, \'{}\'::jsonb), coalesce(?::boolean, false))
             ON CONFLICT (tenant_id, user_id, report) DO UPDATE SET filters = coalesce(?::jsonb, report_preferences.filters), pinned = coalesce(?::boolean, report_preferences.pinned), updated_at = clock_timestamp()', [
            (string) Str::uuid7(), $this->context->tenantId(), $this->user($request)->identifier(), $report,
            $json = $kept === null ? null : json_encode($kept, JSON_THROW_ON_ERROR), $flag = $pinned === null ? null : ($pinned ? 'true' : 'false'), $json, $flag,
        ]);

        return response()->json(['ok' => true]);
    }

    public static function refusal(MetricRefused $e): JsonResponse
    {
        return ProblemDetails::response($e->reason === MetricRefused::DIMENSION || $e->reason === MetricRefused::LIVE ? ErrorCode::ValidationFailed : ErrorCode::Forbidden, $e->reason === MetricRefused::DIMENSION || $e->reason === MetricRefused::LIVE ? 422 : 403, (string) __('reports.refused.'.$e->reason), extra: ['reason' => $e->reason]);
    }

    private function refused(InvalidArgumentException $e): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $e->getMessage());
    }

    /** @return array<string, mixed> */
    private function base(Request $request, string $page): array
    {
        $viewer = $this->viewer($request);

        return [
            'copy' => __('reports_pages'),
            'charts' => __('reports_charts'),
            'can' => $this->capabilities->for($this->user($request), $page),
            'timezone' => app(ReportClock::class)->timezone(),
            'scope' => $viewer->scope,
            'presets' => ReportRange::PRESETS,
            'health' => app(ReportHealth::class)->now(),
        ];
    }

    /** @return array<string, mixed> range and filters of the address: filters[queue][]=… */
    private function input(Request $request): array
    {
        /** @var array<string, mixed> $query */
        $query = $request->query();

        return array_intersect_key($query, array_flip(['preset', 'from', 'to', 'compare', 'filters']));
    }

    private function remembered(User $user, string $family): ReportAsk
    {
        $kept = Cast::map(DB::table('report_preferences')->where('user_id', $user->identifier())->where('report', $family)->value('filters'));
        try {
            return ReportAsk::from($kept + ['preset' => 'last_30_days', 'compare' => 'previous']);
        } catch (InvalidArgumentException) {
            return ReportAsk::from(['preset' => 'last_30_days', 'compare' => 'previous']);
        }
    }

    private function opened(User $user, string $family): void
    {
        DB::statement('INSERT INTO report_preferences (id, tenant_id, user_id, report, opened_at) VALUES (?, ?, ?, ?, clock_timestamp()) ON CONFLICT (tenant_id, user_id, report) DO UPDATE SET opened_at = excluded.opened_at',
            [(string) Str::uuid7(), $this->context->tenantId(), $user->identifier(), $family]);
    }

    /** @return array{pinned: list<string>, recent: list<string>} */
    private function kept(User $user): array
    {
        $rows = DB::table('report_preferences')->where('user_id', $user->identifier())->orderByDesc('opened_at')->orderBy('report')->get(['report', 'pinned', 'opened_at']);

        return [
            'pinned' => array_values(array_filter(Cast::strings($rows->where('pinned', true)->pluck('report')->all()), ReportBook::has(...))),
            'recent' => array_slice(array_values(array_filter(Cast::strings($rows->whereNotNull('opened_at')->pluck('report')->all()), ReportBook::has(...))), 0, 5),
        ];
    }

    /**
     * The chips of the filter bar: the chosen values with their names, and whether one is gone (EC-11).
     *
     * @return list<array{dimension: string, id: string, label: string, deleted: bool}>
     */
    private function chosen(ReportAsk $ask, ReportViewer $viewer): array
    {
        $out = [];
        foreach ($ask->filters->chosen as $dimension => $values) {
            foreach (app(Names::class)->chosen($dimension, $values, $viewer, app()->getLocale()) as $id => $name) {
                $out[] = ['dimension' => $dimension, 'id' => (string) $id] + $name;
            }
        }

        return $out;
    }

    private function viewer(Request $request): ReportViewer
    {
        return ReportViewer::of($this->user($request));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
