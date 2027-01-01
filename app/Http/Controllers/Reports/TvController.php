<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Domain\Foundation\Tenancy\TenantState;
use App\Domain\Reports\Dashboards\BoardPanels;
use App\Domain\Reports\Dashboards\BoardReader;
use App\Domain\Reports\Dashboards\BoardRefused;
use App\Domain\Reports\Dashboards\BoardWidget;
use App\Domain\Reports\Dashboards\TvConfig;
use App\Domain\Reports\Dashboards\TvScreen;
use App\Domain\Reports\Dashboards\TvScreens;
use App\Domain\Reports\Dashboards\TvToken;
use App\Domain\Reports\Dashboards\WallFloor;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RunsWithinTenant;
use App\Support\Tenancy\TenantNotResolved;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Doc 15 FR-12, SEC-04: the wall. Two doors read with the token in the address, `wall` and `numbers`; they have no session,
 * no cookie and no signed-in person, and nothing in the product can be changed with a token. The others are the staff's:
 * they open and end a wall.
 */
final class TvController extends Controller
{
    use RunsWithinTenant;

    public function __construct(private readonly TvScreens $screens, private readonly BoardPanels $panels, private readonly WallFloor $floor) {}

    public function wall(Request $request, string $token): Response
    {
        return $this->behind($token, function (TvScreen|string|null $screen) use ($request): Response {
            $page = Inertia::render('Reports/Tv', match (true) {
                $screen instanceof TvScreen => ['state' => 'on', 'charts' => __('reports_charts'), 'wall' => $this->describe($screen)],
                default => ['state' => $screen ?? 'gone'],
            } + ['copy' => __('reports_builder.tv'), 'locale' => app()->getLocale()]);

            return $this->unkept($page->toResponse($request)->setStatusCode($screen === null ? 404 : 200));
        });
    }

    /** The numbers of one page of the wall. The settings travel along, so that "Apply to wall" needs nobody at the wall. */
    public function numbers(Request $request, string $token): Response
    {
        return $this->behind($token, function (TvScreen|string|null $screen) use ($request): Response {
            if ($screen === null) {
                return $this->unkept(ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports_builder.refused.not_found')));
            }
            if (is_string($screen)) {
                return $this->unkept(response()->json(['state' => 'off']));
            }
            $pages = $this->pages($screen);
            $at = Cast::int($request->query('page'));
            $widgets = $pages[$at]['widgets'] ?? $pages[0]['widgets'] ?? [];

            return $this->unkept(response()->json(['state' => 'on', 'page' => isset($pages[$at]) ? $at : 0, 'wall' => $this->describe($screen), 'panels' => (object) $this->read($widgets, $screen)]));
        });
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['screens' => $this->screens->of($this->user($request))]);
    }

    public function open(Request $request, BoardReader $boards, CapabilityMapProvider $maps): JsonResponse
    {
        $user = $this->user($request);
        $id = Cast::str($request->input('dashboard_id'));
        $board = $id === null ? null : $boards->find($id, $user);
        if ($id !== null && $board === null) {
            return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports_builder.refused.not_found'));
        }
        if ($id === null && ! $maps->mapFor($user)->allows('reports.supervisor.live')) {
            return ProblemDetails::response(ErrorCode::Forbidden, 403, (string) __('rbac.denied', ['permission' => 'reports.supervisor.live']), extra: ['permission' => 'reports.supervisor.live']);
        }
        try {
            $made = $this->screens->open($user, $board, Cast::str($request->input('label')) ?? '', $request->integer('days'));
        } catch (BoardRefused $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $e->getMessage(), extra: ['reason' => $e->reason]);
        }

        return response()->json(['id' => $made['id'], 'url' => route('reports.tv.wall', ['token' => $made['token']]), 'expires_at' => $made['expires_at'], 'screens' => $this->screens->of($user, $board?->id)], 201);
    }

    public function revoke(Request $request, string $screen): JsonResponse
    {
        if (! $this->screens->revoke($this->user($request), $screen)) {
            return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports_builder.refused.not_found'));
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Binds the company the token was made in, looks the screen up inside it, and lets it go again. A token nobody made, one
     * that was ended and one that ran out come to the same place and get the same answer, in the same language.
     *
     * @param  callable(TvScreen|string|null): Response  $answer
     */
    private function behind(string $token, callable $answer): Response
    {
        $counted = static function (TvScreen|string|null $screen) use ($answer): Response {
            if ($screen === null) {
                Log::info('a wall link that is not valid was opened', ['metric' => 'reports.tv.dead_link']);
            }

            return $answer($screen);
        };
        $tenant = TvToken::tenant($token);
        if ($tenant !== null) {
            try {
                $open = app(TenantResolver::class)->resolveTrustedTenantId($tenant, ResolutionSource::StaffSession)->state === TenantState::Active;
            } catch (TenantNotResolved) {
                $open = false;
            }
            $tenant = $open ? $tenant : null;
        }
        if ($tenant === null) {
            return $counted(null);
        }

        return $this->withinTenant($tenant, function () use ($token, $counted): Response {
            $screen = $this->screens->show($token);
            $before = app()->getLocale();
            if ($screen instanceof TvScreen && in_array($screen->language, ['en', 'am'], true)) {
                app()->setLocale($screen->language);
            }
            try {
                return $counted($screen);
            } finally {
                app()->setLocale($before); // the worker outlives the request (ApplyUserLocale, property 1)
            }
        });
    }

    /** @return array<string, mixed> */
    private function describe(TvScreen $screen): array
    {
        $config = $this->config($screen);

        return [
            'name' => $this->name($screen),
            'scope' => $screen->viewer->scope,
            'timezone' => app(ReportClock::class)->timezone(),
            'version' => $screen->board->version ?? 0,
            'rotation_seconds' => $config->rotation, 'refresh_seconds' => $config->refresh, 'high_contrast' => $config->contrast, 'reduce_motion' => $config->still, 'theme' => $config->theme,
            'range' => $this->ask($screen)->range->toArray(),
            'pages' => array_map(static fn (array $page): array => ['name' => $page['name'], 'widgets' => array_map(static fn (BoardWidget $widget): array => ['id' => $widget->id, 'x' => $widget->x, 'y' => $widget->y, 'w' => $widget->w, 'h' => $widget->h, 'type' => Cast::str($widget->spec['type'] ?? null) ?? ''], $page['widgets'])], $this->pages($screen)),
        ];
    }

    /** @return list<array{name: string, widgets: list<BoardWidget>}> */
    private function pages(TvScreen $screen): array
    {
        $name = $this->name($screen);

        // the live floor is one page, made for this height; a board is cut into pages or has its own
        return $screen->board === null ? [['name' => $name, 'widgets' => WallFloor::widgets()]] : $this->config($screen)->turn($screen->board->widgets, $name);
    }

    /**
     * @param  list<BoardWidget>  $widgets
     * @return array<string, array<string, mixed>>
     */
    private function read(array $widgets, TvScreen $screen): array
    {
        $own = $screen->board === null ? $this->floor->read($widgets, $screen->viewer) : [];
        $rest = array_values(array_filter($widgets, static fn (BoardWidget $widget): bool => ! isset($own[$widget->id])));

        return $own + $this->panels->read($rest, $this->ask($screen), $screen->viewer, app()->getLocale(), wall: true);
    }

    private function config(TvScreen $screen): TvConfig
    {
        return $screen->board->tv ?? TvConfig::from(['refresh_seconds' => 10]);
    }

    private function ask(TvScreen $screen): ReportAsk
    {
        return $screen->board?->opening() ?? ReportAsk::from(['preset' => 'today']);
    }

    private function name(TvScreen $screen): string
    {
        return $screen->board->name ?? (string) __('reports_builder.starter.live_floor.name');
    }

    /** The address is the key: no copy in a cache, no index, and no page elsewhere hears of it. */
    private function unkept(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
