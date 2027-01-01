<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Domain\Reports\Live\AlertFeed;
use App\Domain\Reports\Live\AlertTruth;
use App\Domain\Reports\Live\FloorDetails;
use App\Domain\Reports\Live\FloorPoke;
use App\Domain\Reports\Live\FloorScope;
use App\Domain\Reports\Live\FloorStore;
use App\Domain\Reports\Live\FloorView;
use App\Domain\Reports\Query\FormulaCard;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\PageCapabilities;
use App\Support\Realtime\SocketAddress;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Doc 15 FR-10 / FR-11: the supervisor's live floor. The page is drawn at once and asks for its numbers afterwards; every
 * door here only reads. What a supervisor DOES goes through the doors of Doc 07 and Doc 11 (`inbox.ticket.reassign`,
 * `inbox.queue.pull_in`, `inbox.status.force`, `inbox.queue.broadcast` …), with their rights and their audit entries.
 */
final class LiveFloorController extends Controller
{
    public function __construct(private readonly FloorDetails $details) {}

    public function show(Request $request, PageCapabilities $capabilities, TenantContext $context, ReportClock $clock, MetricRegistry $metrics, FormulaCard $formula): Response
    {
        $user = $this->user($request);
        $formulas = [];
        foreach (['waiting', 'oldest_wait', 'active_chats', 'agents_online', 'sla_at_risk', 'breaches_today'] as $tile) {
            $formulas[$tile] = $formula->of($metrics->get('live.'.$tile)); // FR-03: the "?" beside every number
        }

        return Inertia::render('Reports/Live', [
            'copy' => __('reports_pages'),
            'live' => __('reports_live'),
            'record' => __('inbox.ticket_panel'), // the words of the routing record, as in the ticket's timeline
            'charts' => __('reports_charts'),
            'formulas' => $formulas,
            'can' => $capabilities->for($user, 'Reports/Live'),
            'timezone' => $clock->timezone(),
            'tenantId' => $context->tenantId(),
            'userId' => $user->identifier(),
            'userName' => $user->name,
            'realtime' => SocketAddress::forBrowser(),
        ]);
    }

    /** ?department= one department · ?fresh=1 after a step of one's own: do not wait until the event comes round. */
    public function data(Request $request, FloorView $view): JsonResponse
    {
        if ($request->boolean('fresh')) {
            FloorPoke::changed();
        }
        $department = Cast::str($request->query('department'));

        return response()->json($view->for($this->user($request), $department !== null && Str::isUuid($department) ? $department : null));
    }

    /** The feed on its own; ?window=today reaches back to midnight, past the hour the board shows. */
    public function alerts(Request $request, FloorStore $store, AlertTruth $truth, AlertFeed $feed): JsonResponse
    {
        $user = $this->user($request);
        $picture = $store->read()['picture'];
        $raw = $request->query('window') === 'today'
            ? $truth->read($picture['day_us'], $picture['read_us'], $picture['queues'], $picture['agents'], $picture['cap_minutes'])
            : $picture['alerts'];

        return response()->json(['alerts' => $feed->write($raw, $picture, new FloorScope(ReportViewer::of($user), $picture), $user)]);
    }

    public function queue(Request $request, string $queueId): JsonResponse
    {
        return $this->answer($this->details->queue($this->user($request), $queueId, Cast::str($request->query('cursor'))));
    }

    public function agent(Request $request, string $userId): JsonResponse
    {
        return $this->answer($this->details->agent($this->user($request), $userId));
    }

    public function reassign(Request $request, string $ticketId): JsonResponse
    {
        return $this->answer($this->details->reassign($this->user($request), $ticketId));
    }

    public function undo(Request $request, string $ticketId, string $recordId): JsonResponse
    {
        return $this->answer($this->details->undo($this->user($request), $ticketId, $recordId));
    }

    public function pullIn(Request $request, string $queueId): JsonResponse
    {
        return $this->answer($this->details->pullIn($this->user($request), $queueId, Cast::str($request->query('q'))));
    }

    public function recipients(Request $request, string $queueId): JsonResponse
    {
        return $this->answer($this->details->recipients($this->user($request), $queueId));
    }

    /** @param array<string, mixed>|null $found */
    private function answer(?array $found): JsonResponse
    {
        return $found === null ? ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports_live.not_found')) : response()->json($found);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
