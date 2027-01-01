<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inbox;

use App\Domain\Inbox\ReadModels\ProjectorStatus;
use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Notifications\NoticeWords;
use App\Domain\Telegram\Connections\ConnectionAlerts;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\BuildId;
use App\Support\Values\Scalar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * FR-26 (the bell) + FR-28 (agent status) doors — S07 step 12.
 *
 * Bell reads ride the audience key; mark-all-read is a per-user
 * workspace-STATE write and rides views.manage per the R-26 AMENDMENT (the
 * FIFTH sibling — cited, not re-ruled; flagged at the step-12 checkpoint).
 * Status set-own is the SAME class (SIXTH sibling, same citation) — a Read
 * Only principal is never routable, so its exclusion is coherent routing
 * truth, not just sweep hygiene. The FORCE door is Doc 03's
 * supervision.agent_status.force and AUDITS with attribution.
 */
final class StatusNotificationsController extends Controller
{
    public function __construct(
        private readonly AgentStatus $status,
        private readonly AuditLogger $audit,
        private readonly NoticeWords $words,
    ) {}

    public function notifications(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // The render data resolves from TRUTH at read time (the row stores
        // identifiers only — Q7): the ticket number from the canonical list
        // row, the mention's actor name from the minting event's author.
        /** @var list<object> $rows */
        $rows = DB::table('inbox_notifications as n')
            ->leftJoin('ticket_list_items as t', 't.ticket_id', '=', 'n.ticket_id')
            ->leftJoin('events as e', DB::raw("(n.payload->>'event_id')::uuid"), '=', 'e.id')
            ->leftJoin('users as a', DB::raw("(e.payload->>'author_id')::uuid"), '=', 'a.id')
            ->where('n.user_id', $user->identifier())
            ->whereRaw("NOT jsonb_exists(n.payload, 'quiet')") // stored for the view "mentions", not wanted in the bell (Doc 16 FR-09)
            ->orderByDesc('n.created_at')
            ->limit(50)
            ->get([
                'n.id', 'n.category', 'n.ticket_id', 'n.conversation_id', 'n.payload', 'n.read_at', 'n.created_at',
                't.number as ticket_number', 'a.name as actor_name',
                // Doc 05 FR-09: which support account a connection row is about.
                DB::raw("(SELECT c.account_name FROM telegram_business_connections c
                    WHERE c.connection_id = n.payload->>'connection_id' ORDER BY c.created_at DESC LIMIT 1) AS account_name"),
                // Doc 15 FR-16/FR-17: which file or schedule a report row is about.
                DB::raw("coalesce((SELECT s.name FROM report_schedules s WHERE s.id::text = n.payload->>'schedule_id'),
                    (SELECT x.file_name FROM report_exports x WHERE x.id::text = n.payload->>'export_id'),
                    (SELECT x.reference FROM report_exports x WHERE x.id::text = n.payload->>'export_id')) AS report_name"),
            ])
            ->all();

        return new JsonResponse([
            'notifications' => array_map(function (object $row): array {
                /** @var array<string, mixed> $data */
                $data = (array) $row;
                /** @var array<string, mixed> $facts */
                $facts = is_string($row->payload ?? null) ? (array) json_decode((string) $row->payload, true, 8, JSON_THROW_ON_ERROR) : [];
                $data['payload'] = $facts;
                // The words of a kind the bell has no sentence of its own for, and where a press leads.
                $said = $this->words->of(Scalar::text($data['category'] ?? ''), $facts, is_string($data['ticket_id'] ?? null) ? $data['ticket_id'] : null, app()->getLocale());
                $data['said'] = $said['title'];
                $data['more'] = $said['text'];
                $data['href'] = $said['href'];

                return $data;
            }, $rows),
            'unread' => DB::table('inbox_notifications')->where('user_id', $user->identifier())->whereNull('read_at')->whereRaw("NOT jsonb_exists(payload, 'quiet')")->count(),
        ]);
    }

    /** The R-19b grant allows UPDATE of read_at ONLY — physics, not manners. */
    public function markAllRead(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        DB::table('inbox_notifications')
            ->where('user_id', $user->identifier())
            ->whereNull('read_at')
            ->update(['read_at' => DB::raw('clock_timestamp()')]);

        return new JsonResponse(['ok' => true]);
    }

    public function currentStatus(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Doc 05 FR-09: people who are away, or may only read, send no heartbeat; they ask here.
        return new JsonResponse($this->withAttributionName($this->status->current($user->identifier())) + $this->listAge()
            + ['connection_alerts' => app(ConnectionAlerts::class)->forBanner(), 'build_id' => app(BuildId::class)->current()]);
    }

    /**
     * FR-28's attribution render data: "set by Dawit" needs the NAME; the id
     * stays server-side.
     *
     * @param  array{status: string, reason: string|null, since: string|null, set_by_user_id: string|null}  $current
     * @return array<string, mixed>
     */
    private function withAttributionName(array $current): array
    {
        $setByName = null;
        if (is_string($current['set_by_user_id'])) {
            /** @var string|null $setByName */
            $setByName = DB::table('users')->where('id', $current['set_by_user_id'])->value('name');
        }

        return ['status' => $current['status'], 'reason' => $current['reason'], 'since' => $current['since'], 'set_by_name' => $setByName];
    }

    public function setStatus(Request $request): JsonResponse
    {
        /** @var array{status: string, reason?: string} $input */
        $input = $request->validate([
            'status' => ['required', 'string', 'in:online,away,offline'],
            'reason' => ['sometimes', 'string', 'in:manual,auto_idle,logout'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $this->status->set($user, $input['status'], $input['reason'] ?? 'manual');

        return new JsonResponse($this->withAttributionName($this->status->current($user->identifier())));
    }

    public function heartbeat(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->status->heartbeat($user);

        // The REAL status rides the answer (repair, FR-28): a page that slept
        // past the 90 s window was set Away server-side and gets no more
        // tickets — the dot must say so. Read AFTER the beat: a row nobody
        // materialized yet is still truthfully online; a row already away
        // stays away (a heartbeat never brings an agent back by itself —
        // the page offers "Go online").
        return new JsonResponse([
            'ok' => true,
            // Doc 05 FR-09/SEC-04: an inbox left open all day must still turn red.
            'connection_alerts' => app(ConnectionAlerts::class)->forBanner(),
            // FR-30: with a living socket this is the only question an open inbox still asks.
            'build_id' => app(BuildId::class)->current(),
        ] + $this->listAge() + $this->withAttributionName($this->status->current($user->identifier())));
    }

    /**
     * FS-01/BR-01: the "Live updates delayed" banner's live feed rides the question the page
     * already asks every 30 s — Online or not — so there is no new request.
     *
     * @return array{projector_stale_seconds: int|null, projector_pending: bool}
     */
    private function listAge(): array
    {
        $answer = app(ProjectorStatus::class)->answer();

        return ['projector_stale_seconds' => $answer['stale_seconds'], 'projector_pending' => $answer['pending']];
    }

    /** Doc 03 supervision.agent_status.force — audited, attributed. */
    public function forceStatus(Request $request, string $userId): JsonResponse
    {
        /** @var array{status: string} $input */
        $input = $request->validate(['status' => ['required', 'string', 'in:online,away,offline']]);

        /** @var User $supervisor */
        $supervisor = $request->user();

        if (! DB::table('users')->where('id', $userId)->exists()) {
            return new JsonResponse(['ok' => false], 404);
        }

        $this->status->force($supervisor, $userId, $input['status']);

        // SEC-03: actor + target + the forced state (the DeclareAuditAction
        // handler-writes-the-entry pattern).
        $this->audit->record(
            'agent.status_forced',
            'user',
            $userId,
            \App\Support\Audit\AuditActor::Staff,
            ['status' => $input['status']],
            $supervisor->identifier(),
        );

        return new JsonResponse($this->status->current($userId));
    }
}
