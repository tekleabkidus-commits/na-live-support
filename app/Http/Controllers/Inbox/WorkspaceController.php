<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inbox;

use App\Domain\Branding\Assets\StaffPictures;
use App\Domain\Inbox\Health\ChannelHealthState;
use App\Domain\Inbox\ReadModels\ProjectorStatus;
use App\Domain\Inbox\Sync\SyncReader;
use App\Domain\Inbox\Views\SystemViewRail;
use App\Domain\Modules\ModuleGate;
use App\Domain\Notifications\Choices;
use App\Domain\Settings\CompanyName;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\BuildId;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Rbac\WorkspaceLinks;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The B1-S01 shell's page door (S07 step 8) — GET /inbox renders the
 * workspace with everything the FIRST paint needs so the shell is useful
 * before a single realtime frame arrives: the seven system views with their
 * per-viewer channel hashes and TRUE counts (T-03: server ZCARD, never a
 * client derivation), the viewer's saved views, the prefs blob (FR-01
 * persisted region sizes, §9 density, FR-08 view order), the FR-03 health
 * rollup (step 3's ChannelHealthState — the indicator renders state, it
 * never infers it), and the FR-30 build id.
 *
 * `tickets.view` — a pure READ of what the viewer could already see; the
 * R-26 principle governs the WRITE doors, not this one.
 */
final class WorkspaceController extends Controller
{
    /** @param array{conversation_id: string, ticket_id: string|null}|null $initialThread */
    public function show(Request $request, ?array $initialThread = null): Response
    {
        $context = app(TenantContext::class);
        $health = app(ChannelHealthState::class);
        $projector = app(ProjectorStatus::class);
        $capabilities = app(CapabilityMapProvider::class);

        /** @var User $user */
        $user = $request->user();

        /** @var list<object{id: string, name: string, owner_user_id: string, shared_to_type: string|null}> $saved */
        $saved = DB::table('inbox_saved_views')
            ->whereNull('deleted_at')
            ->where(function (\Illuminate\Database\Query\Builder $query) use ($user): void {
                $query->where('owner_user_id', $user->identifier())
                    ->orWhereNotNull('shared_to_type');
            })
            ->orderBy('name')
            ->get(['id', 'name', 'owner_user_id', 'shared_to_type'])
            ->all();

        /** @var string|null $prefs */
        $prefs = DB::table('inbox_user_prefs')->where('user_id', $user->identifier())->value('prefs');

        $map = $capabilities->mapFor($user);
        $modules = app(ModuleGate::class);
        $copilot = $modules->on('ai_copilot.enabled');

        $states = $health->all();

        $tenantName = app(CompanyName::class)->now();

        return Inertia::render('Inbox/Workspace', [
            // C-08: every visible string is an i18n key resolved server-side
            // (user language → tenant default → English).
            't' => array_replace_recursive((array) __('inbox'), ['thread' => ['set_aside' => __('messaging.lane.skipped')]]),
            // S08 escalation #3 part 2 (the slot fill): the Customer panel's
            // own strings ride the same C-08 chain.
            'tCustomers' => array_merge((array) __('customers.panel'), (array) __('customers.fields')),
            // S09 step 12 (the COUNTERSIGNED Doc 07 slot-fill packet): the
            // Copilot tab + composer AI actions' strings and AC-08's banner
            // state (the OFF kill-switch rows — empty renders nothing).
            'tAi' => array_merge((array) __('ai.ui'), ['notice' => (array) __('ai.copilot.notice')]),
            'aiBanner' => ['off' => app(\App\Domain\Ai\KillSwitch\KillSwitches::class)->bannerState()],
            // Doc 05 FR-09/SEC-04: support accounts that do not work, for everyone who answers customers.
            'connectionAlerts' => app(\App\Domain\Telegram\Connections\ConnectionAlerts::class)->forBanner(),
            'connectionAlertsLink' => $map->allows('telegram.connections.manage') ? __('telegram.alerts.open') : '',
            'tenantName' => $tenantName,
            'views' => app(SystemViewRail::class)->forViewer($user),
            'savedViews' => array_map(fn (object $row): array => [
                'id' => $row->id,
                'name' => $row->name,
                'own' => $row->owner_user_id === $user->identifier(),
                'shared' => $row->shared_to_type !== null,
            ], $saved),
            'faces' => (object) app(StaffPictures::class)->all(), // R-D10-2: a picture beside a colleague's name
            'mutedUntil' => app(Choices::class)->profile($user->identifier())['muted_until']?->toIso8601ZuluString(), // Doc 16 FR-09
            'prefs' => $prefs !== null ? json_decode($prefs, true, 16, JSON_THROW_ON_ERROR) : (object) [],
            'health' => [
                'states' => (object) $states,
                // FR-03 rollup (Doc 05 FR-29): the dot shows the WORST state.
                'worst' => $this->worst($states),
            ],
            'projectorStaleSeconds' => $projector->staleSeconds(),
            'tenantId' => $context->tenantId(),
            // FR-04/FR-29: where the live connection is, told to the page when it runs — never
            // built into the bundle — and where this page's first catch-up starts (T-07).
            'realtime' => $this->realtime(),
            'syncCursor' => app(SyncReader::class)->startCursor(),
            'buildId' => app(BuildId::class)->current(),
            // D3 (step 14, SS-04's bar + the advisor's precision): the legal
            // next states a UI renders come from the MATRIX AS DATA,
            // intersected with THIS viewer's capabilities server-side —
            // absence is the render posture; the refused strip stays the
            // RACE surface (legal at render, refused at execution).
            'transitions' => (function () use ($map): array {
                $matrix = app(\App\Domain\Tickets\Transitions\TransitionMatrix::class);
                $out = [];
                foreach (\App\Domain\Tickets\Transitions\TicketStatus::cases() as $from) {
                    $targets = [];
                    foreach ($matrix->legalTargets($from) as $to) {
                        /** @var array{permission: string} $edge */
                        $edge = $matrix->edge($from, $to);
                        if ($map->allows($edge['permission'])) {
                            $targets[] = $to->value;
                        }
                    }
                    $out[$from->value] = $targets;
                }

                return $out;
            })(),
            'can' => [
                'views_manage' => $map->allows('views.manage'),
                'views_share' => $map->allows('views.share'),
                'tickets_create' => $map->allows('tickets.create'),
                // S07 step 13: FR-31's action bindings and B2-S01's mobile
                // affordances render capability-gated (BR-01: no affordance
                // for a door the holder cannot open; N-19: render gate only —
                // the services re-check the same keys as the layer of record).
                'tickets_assign' => $map->allows('tickets.assign'),
                'tickets_assign_self' => $map->allows('tickets.assign_self'),
                'tickets_priority_change' => $map->allows('tickets.priority.change'),
                'tickets_tags_manage' => $map->allows('tickets.tags.manage'),
                'tickets_status_change' => $map->allows('tickets.status.change'),
                'tickets_edit' => $map->allows('tickets.edit'),
                'tickets_follow' => $map->allows('tickets.follow'),
                'tickets_merge' => $map->allows('tickets.merge'),
                'tickets_reply' => $map->allows('tickets.reply'),
                // Step 14 (B1-S04 operation dialogs) — derivations of the
                // EXISTING catalog keys, catalog untouched.
                'tickets_escalate' => $map->allows('tickets.escalate'),
                'tickets_spam_mark' => $map->allows('tickets.spam.mark'),
                'tickets_split' => $map->allows('tickets.split'),
                'tickets_department_change' => $map->allows('tickets.department.change'),
                'tickets_note' => $map->allows('tickets.note'),
                // Unit D (C15/C16): the bulk bar's Close — the EXISTING
                // tickets.close key, catalog untouched.
                'tickets_close' => $map->allows('tickets.close'),
                // S09 step 12 (countersigned packet): Doc 09's render-gates, DERIVED from existing keys.
                'ai_copilot_use' => $copilot && $map->allows('ai.copilot.use'),
                'ai_copilot_insert' => $copilot && $map->allows('ai.copilot.insert_draft'),
            ],
            // FR-03/FR-23: the other staff pages this person may open.
            'links' => app(WorkspaceLinks::class)->for($user),
            // EC-07 (step 13): the handshake's clock anchor — DB time, the
            // same source SyncReader answers with; the client renders
            // relative times from (server_now − local now), never raw client.
            'serverNow' => (function (): string {
                /** @var object{now: string} $clock */
                $clock = DB::selectOne('select clock_timestamp() as now');

                return $clock->now;
            })(),
            // FR-31/T-06 (step 13): the optimistic claim patches the row with
            // the actor's own id before the server answers — it needs to know it.
            'userId' => $user->identifier(),
            // Doc 07 SEC-03 (owner ruling 2026-12-29): the browser's waiting replies are
            // bound to the sign-in they were written under. The same on every load of one
            // sign-in, different after a new one — and neither the session nor its time.
            'sessionMark' => hash_hmac('sha256', 'inbox-session-mark|'.$user->identifier().'|'.$this->signedInAt($request), config()->string('app.key')),
            'tabBadges' => $this->tabBadges($request, $user, $initialThread['conversation_id'] ?? null),
            // Doc 11 SEAM (FR-05): the queue-view TYPE renders against the
            // fixture rows in the browser proof; membership/config are
            // Doc 11's. Empty everywhere else — the section hides itself.
            // Doc 07 FR-05 REAL (S11 step 11a, STOP-H): per effective membership; the seam and its door are gone.
            'queueViews' => app(\App\Domain\Inbox\Views\QueueViews::class)->forViewer($user),
            // FR-28: the status control's first paint + BR-06's registered
            // idle policy; FR-26: the bell badge's first value (T-03 posture:
            // a server count, never a client derivation).
            'agentStatus' => $this->statusWithAttribution($user),
            'awayIdleMinutes' => is_numeric($idle = app(\App\Support\Settings\SettingsRepository::class)->get('inbox.away.idle_minutes')) ? (int) $idle : 10,
            'bellUnread' => DB::table('inbox_notifications')->where('user_id', $user->identifier())->whereNull('read_at')->whereRaw("NOT jsonb_exists(payload, 'quiet')")->count(),
            'initialThread' => $initialThread,
            // N-19: the flag hides the RENDER only (FR-18's voice button).
            'features' => [
                'voice_recording' => $modules->on('inbox.voice_recording'),
                // Doc 16 FR-12: what a module that is off takes off the page.
                'sla' => $modules->on('sla.enabled'),
                'translation' => $modules->on('translation.enabled'),
            ],
        ]);
    }

    /**
     * FR-15 deep link /inbox/t/{ticket}: resolves THROUGH the viewer's scope;
     * missing and out-of-scope answer the SAME 404-pattern page with "search
     * instead" (EC-01/C-10 — sabotage #15 makes them distinguishable and the
     * proof goes red). HTTP 404 on the page response itself: no existence
     * oracle in the status line either.
     */
    public function openTicket(Request $request, string $ticketId): \Symfony\Component\HttpFoundation\Response
    {
        /** @var User $user */
        $user = $request->user();

        $query = \App\Models\TicketListItem::query()->where('ticket_id', $ticketId);
        app(\App\Support\Rbac\Scopes\ScopeSets::class)->apply($query, 'tickets', $user, \App\Domain\Inbox\ReadModels\ListReadModel::columns());
        /** @var \App\Models\TicketListItem|null $row */
        $row = $query->first();

        if ($row === null) {
            return $this->notFoundPatternPage($request);
        }

        $conversationIdRaw = $row->getAttribute('conversation_id');

        return $this->show($request, [
            'conversation_id' => is_string($conversationIdRaw) ? $conversationIdRaw : '',
            'ticket_id' => $ticketId,
        ])->toResponse($request);
    }

    /** FR-15 deep link /inbox/c/{conversation} — same pattern, same 404 shape. */
    public function openConversation(Request $request, string $conversationId): \Symfony\Component\HttpFoundation\Response
    {
        /** @var User $user */
        $user = $request->user();

        $query = \App\Models\TicketListItem::query()->where('conversation_id', $conversationId);
        app(\App\Support\Rbac\Scopes\ScopeSets::class)->apply($query, 'tickets', $user, \App\Domain\Inbox\ReadModels\ListReadModel::columns());
        if (! $query->exists()) {
            return $this->notFoundPatternPage($request);
        }

        return $this->show($request, [
            'conversation_id' => $conversationId,
            'ticket_id' => null,
        ])->toResponse($request);
    }

    private function notFoundPatternPage(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        \Illuminate\Support\Facades\Log::info('inbox deep-link 404-pattern served', [
            'metric' => 'security.cross_tenant_probe',
        ]);

        return Inertia::render('Inbox/NotFoundPattern', ['t' => __('inbox.notfound')])
            ->toResponse($request)
            ->setStatusCode(404);
    }

    /**
     * §9 badge dots — Doc 08 (Customer: RG banner presence) and Doc 09
     * (Copilot: new suggestion) OWN these signals; neither document is built.
     * Production answer: no dots. In local/ci ONLY, `?seam_badges=1` loads
     * the two SEAM FIXTURES so the browser suite proves the rendering
     * contract the owning docs will drive (the ?lang override precedent).
     *
     * @return array{customer: bool, copilot: bool}
     */
    private function tabBadges(Request $request, User $user, ?string $conversationId): array
    {
        // S08 escalation #3 part 2 (ruled): the customer badge is REAL —
        // Doc 08's CustomerTabBadge brain, per viewer, through the no-cache
        // RG repository (E03: the unpermitted answer is false, server-side —
        // the dot itself would be BR-03's inference channel). The customer
        // half of the badge seam RETIRED with it (its fixture deleted);
        // client-side thread switches re-ask through the same brain's door.
        $badges = [
            'customer' => app(\App\Domain\Customers\Rg\CustomerTabBadge::class)->for($conversationId, $user),
            'copilot' => false,
        ];

        if ($request->query('seam_badges') === '1' && app()->environment(['local', 'testing', 'ci'])) {
            /** @var array<string, mixed> $seam */
            $seam = json_decode(
                (string) file_get_contents(base_path('fixtures/inbox/seams/doc09-copilot-badge.json')),
                true,
                8,
                JSON_THROW_ON_ERROR,
            );
            $badges['copilot'] = (bool) ($seam['copilot'] ?? false);
        }

        return $badges;
    }

    /**
     * FR-28: current status with the FORCE attribution resolved to a display
     * name ("set by Dawit") — the id stays server-side, the name renders.
     *
     * @return array{status: string, reason: string|null, since: string|null, set_by_name: string|null}
     */
    private function statusWithAttribution(User $user): array
    {
        $current = app(\App\Domain\Inbox\Status\AgentStatus::class)->current($user->identifier());
        $setByName = null;
        if (is_string($current['set_by_user_id'] ?? null)) {
            /** @var string|null $setByName */
            $setByName = DB::table('users')->where('id', $current['set_by_user_id'])->value('name');
        }

        return [
            'status' => (string) $current['status'],
            'reason' => is_string($current['reason'] ?? null) ? $current['reason'] : null,
            'since' => is_string($current['since'] ?? null) ? $current['since'] : null,
            'set_by_name' => $setByName,
        ];
    }

    /** @param array<string, string> $states */
    private function worst(array $states): string
    {
        if ($states === []) {
            // Empty state store = nothing reported yet. "unknown", NEVER a
            // fabricated healthy (the ChannelHealthState contract).
            return 'unknown';
        }

        foreach (['down', 'degraded'] as $bad) {
            if (in_array($bad, $states, true)) {
                return $bad;
            }
        }

        return 'healthy';
    }

    /** @return array{key: string, host: string, port: int, scheme: string}|null null = no WebSocket server */
    private function realtime(): ?array
    {
        $key = config('reverb.apps.apps.0.key');
        $host = config('reverb.apps.apps.0.options.host');
        $port = config('reverb.apps.apps.0.options.port');
        if (config('broadcasting.default') !== 'reverb' || ! is_string($key) || $key === '' || ! is_string($host) || $host === '') {
            return null;
        }

        return [
            'key' => $key,
            'host' => $host,
            'port' => is_numeric($port) ? (int) $port : 443,
            'scheme' => config('reverb.apps.apps.0.options.scheme') === 'http' ? 'http' : 'https',
        ];
    }

    /** When this sign-in began — stamped once by the session establisher (Doc 02 FR-11). */
    private function signedInAt(Request $request): string
    {
        $stamp = $request->hasSession() ? $request->session()->get(\App\Support\Auth\Sessions\SessionLifetimePolicy::ESTABLISHED_AT) : null;

        // Without a stamp no two page loads may look like one sign-in: the page then asks
        // before it sends an old waiting reply, which is the safe side.
        return is_string($stamp) && $stamp !== '' ? $stamp : (string) \Illuminate\Support\Str::uuid7();
    }
}
