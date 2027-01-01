<?php

declare(strict_types=1);

namespace App\Http\Controllers\Telegram;

use App\Domain\Telegram\Direct\MenuDesigner;
use App\Domain\Telegram\Direct\MenuEditor;
use App\Domain\Telegram\Direct\MenuTargets;
use App\Domain\Telegram\Direct\TemplateEditor;
use App\Domain\Telegram\Direct\TemplateResolver;
use App\Domain\Telegram\Window\WindowObservations;
use App\Models\TelegramBot;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Rbac\PageCapabilities;
use App\Support\Rbac\TelegramNav;
use App\Support\Settings\SettingsRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The B6-S01/S02/S03 admin surfaces (Doc 05 §8/§9; DESIGN-FIDELITY-MANDATE).
 * These pages QUERY tenant-scoped telegram data, so the staff middleware
 * chain binds the tenant and the user's locale drives the server-localized
 * copy (__('telegram.ui.*') resolves en/am, C-08). No pixel baselines are
 * exported for Batch 6 — traceability claims functional-state coverage only.
 */
final class TelegramScreensController
{
    public function __construct(
        private readonly PageCapabilities $capabilities,
        private readonly TelegramNav $nav,
    ) {}

    public function bots(Request $request): Response
    {
        // Revoked accounts are history, not something archiving would disconnect.
        $live = DB::table('telegram_business_connections')->whereIn('state', ['pending', 'active', 'paused'])
            ->groupBy('bot_id')->selectRaw('bot_id, count(*) as n')->pluck('n', 'bot_id');

        $bots = TelegramBot::query()->where('status', 'active')->orderBy('created_at')->get()
            ->map(fn (TelegramBot $bot): array => [
                'id' => $bot->id,
                'username' => $bot->username,
                'display_name' => $bot->display_name,
                'mode' => $bot->mode,
                'status' => $bot->status,
                // FR-29: the real rollup column (step 11 replaced the stub).
                'health' => is_string($h = $bot->getAttribute('health_status')) ? $h : 'healthy',
                'connections' => is_numeric($n = $live[$bot->id] ?? 0) ? (int) $n : 0,
            ])->all();

        $can = $this->can($request, 'Admin/Telegram/Bots');

        return Inertia::render('Admin/Telegram/Bots', [
            't' => __('telegram.ui.bots'),
            ...$this->frame($request, 'bots'),
            'can' => $can,
            'bots' => $bots,
            'connectionAlerts' => app(\App\Domain\Telegram\Connections\ConnectionAlerts::class)->forBotsPage($can['telegram.bots.manage'] ?? false),
            'connectionAlertsLink' => __('telegram.alerts.open'),
            'mode' => 'business',
        ]);
    }

    public function connections(Request $request): Response
    {
        /** @var list<array<string, mixed>> $raw */
        $raw = DB::table('telegram_business_connections as c')->join('telegram_bots as b', 'b.id', '=', 'c.bot_id')
            // The confirm gate takes the first that waits: our own account, before one nobody knows.
            ->orderByRaw("(c.state = 'pending' AND EXISTS (SELECT 1 FROM telegram_business_connections k
                WHERE k.account_user_id = c.account_user_id AND (k.confirmed_at IS NOT NULL OR k.state = 'active'))) DESC")
            ->orderByDesc('c.created_at')
            ->get(['c.id', 'c.connection_id', 'c.account_name', 'c.account_username', 'c.state', 'c.confirmed_at', 'c.can_reply', 'c.last_inbound_at', 'c.sends_blocked_count', 'b.username as bot_username'])
            ->map(static fn (object $c): array => [
                'id' => is_scalar($c->id) ? (string) $c->id : '',
                // The confirm and reject doors are keyed by Telegram's own id, not our row id.
                'connection_id' => is_scalar($c->connection_id) ? (string) $c->connection_id : '',
                'bot_username' => is_scalar($c->bot_username) ? (string) $c->bot_username : '',
                'account_name' => is_scalar($c->account_name) ? (string) $c->account_name : '',
                'account_username' => is_scalar($c->account_username) ? (string) $c->account_username : null,
                'state' => is_scalar($c->state) ? (string) $c->state : '',
                'can_reply' => (bool) $c->can_reply,
                // EC-01: a read-only account nobody confirmed; a pending one has the confirm gate.
                'can_reject' => $c->state === 'paused' && $c->confirmed_at === null,
                'last_inbound' => is_scalar($c->last_inbound_at) ? (string) $c->last_inbound_at : null,
                'sends_blocked' => is_numeric($c->sends_blocked_count) ? (int) $c->sends_blocked_count : 0,
            ])->all();

        $states = array_column($raw, 'state');
        $waiting = array_search('pending', $states, true);
        $pending = $waiting === false ? null : $raw[$waiting];

        // The phone and BotFather steps happen outside this product: an account
        // that reached us is the only proof they were done.
        $steps = match (true) {
            $pending !== null => ['done', 'done', 'active'],
            in_array('active', $states, true) => ['done', 'done', 'done'],
            default => ['active', 'pending', 'pending'],
        };

        return Inertia::render('Admin/Telegram/Connections', [
            't' => __('telegram.ui.connections'),
            ...$this->frame($request, 'connections'),
            'can' => $this->can($request, 'Admin/Telegram/Connections'),
            'connections' => $raw,
            'pending' => $pending,
            'checklist' => [
                ['label' => __('telegram.ui.connections.step_botfather'), 'status' => $steps[0]],
                ['label' => __('telegram.ui.connections.step_phone'), 'status' => $steps[1]],
                ['label' => __('telegram.ui.connections.step_confirm'), 'status' => $steps[2]],
            ],
        ]);
    }

    /**
     * The shared shell's menu words live with the KB copy it was built for.
     *
     * @return array<string, string>
     */
    private function shellWords(): array
    {
        $words = [];
        foreach ((array) __('kb.manager') as $key => $word) {
            if (is_string($word) && str_starts_with((string) $key, 'nav_')) {
                $words[(string) $key] = $word;
            }
        }

        return $words;
    }

    /** @return array<string, bool> */
    private function can(Request $request, string $page): array
    {
        $user = $request->user();

        return $user instanceof User ? $this->capabilities->for($user, $page) : [];
    }

    /** B6-S03 (D01–D04): the reply window, a company setting with what Telegram has shown about it. */
    public function window(Request $request, SettingsRepository $settings, WindowObservations $observations): Response
    {
        $bots = $this->activeBots();
        $staging = ! app()->environment('production');

        return Inertia::render('Admin/Telegram/WindowSettings', [
            't' => __('telegram.ui.window'),
            ...$this->frame($request, 'reply-window'),
            'can' => $this->can($request, 'Admin/Telegram/WindowSettings'),
            'hours' => $this->setting($settings, 'telegram.business.window_hours'),
            'notify' => $this->setting($settings, 'telegram.window.closing_notify'),
            // FR-22 fixes this number for everybody (settings registry: tenant_editable false), so it is shown and not asked.
            'closingHours' => $settings->get('telegram.window.closing_hours'),
            'mostHours' => $observations->mostHours(),
            'record' => $observations->latest(),
            'bots' => array_map(static fn (TelegramBot $bot): array => ['username' => $bot->username, 'mode' => $bot->mode], $bots),
            'samples' => [
                'open' => now()->addMinutes(192)->toIso8601String(),
                'closing' => now()->addSeconds(521)->toIso8601String(),
            ],
            'staging' => $staging,
            'windows' => $staging ? $this->openWindows() : [],
        ]);
    }

    /** B6-S04 (E01–E06, E12–E13): the menu designer. */
    public function menu(Request $request, MenuEditor $menus, MenuTargets $targets, ?string $botId = null): Response
    {
        [$bot, $bots] = $this->chosenBot($botId);
        $options = $targets->options();

        return Inertia::render('Admin/Telegram/MenuDesigner', [
            't' => __('telegram.ui.menu'),
            ...$this->frame($request, 'menu'),
            'bot' => $bot,
            'bots' => $bots,
            'menu' => $bot === null ? null : $menus->state($bot['id']),
            'options' => $options,
            'suggestions' => $menus->suggestions($options),
            // AC-08: the previews show the very lines that the bot puts around the menu (BotTurn::menu, BotReply).
            'botLines' => array_combine(TemplateEditor::LANGUAGES, array_map(static fn (string $language): array => [
                'above' => __('telegram.bot.menu', [], $language),
                'below' => __('workflow.flow.choose_number', [], $language),
            ], TemplateEditor::LANGUAGES)),
            'limits' => ['buttons' => MenuDesigner::MAX_BUTTONS, 'row' => MenuDesigner::MAX_ROW, 'label' => MenuEditor::MAX_LABEL, 'note' => MenuEditor::MAX_NOTE],
        ]);
    }

    /** B6-S05 (E07–E11): templates, variables, commands, the /language gate. */
    public function templates(Request $request, TemplateEditor $templates, TemplateResolver $resolver, MenuEditor $menus, ?string $botId = null): Response
    {
        [$bot, $bots] = $this->chosenBot($botId);
        $model = $bot === null ? null : TelegramBot::query()->find($bot['id']);

        return Inertia::render('Admin/Telegram/Templates', [
            't' => __('telegram.ui.templates'),
            ...$this->frame($request, 'templates'),
            'bot' => $bot,
            'bots' => $bots,
            'requiredKeys' => TemplateResolver::REQUIRED_KEYS,
            'switchedKeys' => TemplateResolver::SWITCHED,
            'templates' => $model === null ? [] : $templates->state($model),
            // §14: what keeps a language out of /language. The same rule the bot itself asks (CommandHandler).
            'missing' => $model === null ? [] : array_combine(
                TemplateEditor::LANGUAGES,
                array_map(static fn (string $language): array => $resolver->missing($model->id, $language), TemplateEditor::LANGUAGES),
            ),
            'menuInEnglish' => $model === null ? 0 : MenuEditor::untranslated($menus->state($model->id)['live']),
            'commands' => ['start', 'menu', 'status', 'human', 'language'],
            'variables' => TemplateEditor::VARIABLES,
            // The preview fills the braces in the language of the message, not of the reader.
            'samples' => array_combine(TemplateEditor::LANGUAGES, array_map(static fn (string $language): array => [
                'first_name' => trans('telegram.ui.templates.sample_first_name', [], $language),
                'queue_wait' => trans('telegram.ui.templates.sample_queue_wait', [], $language),
            ], TemplateEditor::LANGUAGES)),
            'maxLength' => TemplateEditor::MAX_LENGTH,
        ]);
    }

    /** @return list<TelegramBot> */
    private function activeBots(): array
    {
        return array_values(TelegramBot::query()->where('status', 'active')->orderBy('created_at')->orderBy('id')->get()->all());
    }

    /**
     * The bot in the address, or the first one. A company without a bot gets the page's empty state (§8), and an
     * id that is not one of its live bots is not found (C-10).
     *
     * @return array{0: array{id: string, username: string, mode: string}|null, 1: list<array{id: string, username: string, mode: string}>}
     */
    private function chosenBot(?string $botId): array
    {
        $bots = array_map(static fn (TelegramBot $bot): array => ['id' => $bot->id, 'username' => $bot->username, 'mode' => $bot->mode], $this->activeBots());
        if ($botId === null) {
            return [$bots[0] ?? null, $bots];
        }
        $at = array_search($botId, array_column($bots, 'id'), true);
        abort_if($at === false, 404);

        return [$bots[$at], $bots];
    }

    /**
     * What every Telegram page carries: the shell's words, the shared ones, and the tabs this person may open.
     *
     * @return array{nav: array<string, string>, shared: mixed, tabs: list<array{key: string, href: string, label: string, active: bool}>}
     */
    private function frame(Request $request, string $page): array
    {
        $user = $request->user();

        return ['nav' => $this->shellWords(), 'shared' => __('telegram.ui.shared'), 'tabs' => $user instanceof User ? $this->nav->tabs($user, $page) : []];
    }

    /**
     * One setting with its provenance line (Doc 01 §8): the value, who changed it and when, and the version that a
     * save has to name (EC-06).
     *
     * @return array{value: mixed, version: int|null, changed: bool, by: string|null, at: string|null}
     */
    private function setting(SettingsRepository $settings, string $key): array
    {
        $row = DB::table('tenant_settings as s')->leftJoin('users as u', 'u.id', '=', 's.updated_by')
            ->where('s.key', $key)->first(['s.updated_at', 'u.name']);

        return [
            'value' => $settings->get($key),
            'version' => $settings->version($key),
            'changed' => $row !== null,
            'by' => $row !== null && is_string($row->name) ? $row->name : null,
            'at' => $row === null ? null : $this->iso($row->updated_at),
        ];
    }

    /**
     * D04, staging only: chats whose window can be ended by hand. By ticket number, never by the customer's name.
     *
     * @return list<array{id: string, ticket: int|null, closes: string|null}>
     */
    private function openWindows(): array
    {
        return array_values(DB::table('conversations as c')->leftJoin('tickets as t', 't.id', '=', 'c.open_ticket_id')
            ->where('c.channel', 'telegram')->whereIn('c.reply_window_state', ['open', 'closing'])->whereNotNull('c.reply_window_expires_at')
            ->orderBy('c.reply_window_expires_at')->limit(20)->get(['c.id', 't.number', 'c.reply_window_expires_at'])
            ->map(fn (object $c): array => [
                'id' => is_string($c->id) ? $c->id : '',
                'ticket' => is_numeric($c->number) ? (int) $c->number : null,
                'closes' => $this->iso($c->reply_window_expires_at),
            ])->all());
    }

    /** B6-S06 (F01–F12): the health panel for one bot (default: worst first). */
    public function health(Request $request, ?string $botId = null): Response
    {
        abort_unless($botId === null || Str::isUuid($botId), 404);
        $bot = $botId !== null
            ? TelegramBot::query()->findOrFail($botId)
            : TelegramBot::query()->where('status', 'active')
                ->orderByRaw("CASE health_status WHEN 'down' THEN 0 WHEN 'degraded' THEN 1 ELSE 2 END")
                ->orderBy('created_at')->first();
        $words = ['t' => __('telegram.ui.health'), ...$this->frame($request, 'health'), 'can' => $this->can($request, 'Admin/Telegram/Health')];
        if ($bot === null) {
            return Inertia::render('Admin/Telegram/Health', $words + ['bot' => null, 'bots' => []]);
        }
        /** @var \App\Domain\Telegram\Health\HealthRollup $rollup */
        $rollup = app(\App\Domain\Telegram\Health\HealthRollup::class);

        $connections = DB::table('telegram_business_connections')->where('bot_id', $bot->id)
            ->get(['account_name', 'account_username', 'state', 'can_reply', 'last_inbound_at', 'sends_blocked_count'])
            ->map(static fn (object $c): array => [
                'account_name' => is_scalar($c->account_name) ? (string) $c->account_name : '',
                'state' => is_scalar($c->state) ? (string) $c->state : '',
                'can_reply' => (bool) $c->can_reply,
                'last_inbound' => is_scalar($c->last_inbound_at) ? (string) $c->last_inbound_at : null,
                'sends_blocked' => is_numeric($c->sends_blocked_count) ? (int) $c->sends_blocked_count : 0,
            ])->all();

        /** @var SettingsRepository $settings */
        $settings = app(SettingsRepository::class);

        // SEC-03: whoever opens this page reads the last updates of customers, masked. That is written down,
        // as it is behind the viewer's own door (HealthAdminController::rawUpdates).
        $updates = app(\App\Domain\Telegram\Health\RawUpdateLog::class)->read($bot->id);
        if ($updates !== []) {
            app(AuditLogger::class)->record(
                actionKey: 'telegram.raw_updates_viewed',
                entity: 'telegram_bot',
                entityId: $bot->id,
                actorType: AuditActor::Staff,
                payload: ['route' => 'telegram.screens.health'],
                actorId: is_string(auth()->id()) ? auth()->id() : null,
            );
        }

        return Inertia::render('Admin/Telegram/Health', $words + [
            'bots' => array_map(static fn (TelegramBot $b): array => ['id' => $b->id, 'username' => $b->username, 'mode' => $b->mode], $this->activeBots()),
            'bot' => [
                'id' => $bot->id,
                'username' => $bot->username,
                'health_status' => is_string($hs = $bot->getAttribute('health_status')) ? $hs : 'healthy',
                'health_changed_at' => $this->iso($bot->getAttribute('health_changed_at')),
                'pending_updates' => is_numeric($pu = $bot->getAttribute('webhook_pending_updates')) ? (int) $pu : 0,
                'last_error' => $bot->getAttribute('webhook_last_error'),
                'last_inbound_at' => $this->iso($bot->getAttribute('last_inbound_at')),
                'last_polled_at' => $this->iso($bot->getAttribute('last_polled_at')),
                'has_token' => is_string($bot->bot_token), // F11: never the token itself (SEC-01)
                'webhook_path' => is_string($bot->key_id) ? '/hooks/telegram/…' : null,
            ],
            'metrics' => $rollup->panelMetrics($bot->id),
            'hourly' => $this->hourlyBuckets($bot->id),
            'connections' => $connections,
            'rate' => [
                'bot_per_second' => $settings->get('telegram.rate.bot_per_second'),
                'chat_per_second' => $settings->get('telegram.rate.chat_per_second'),
                'bot_max' => 30,
                'chat_max' => 1,
            ],
            'thresholds' => [
                'degraded_pct' => $settings->get('telegram.health.degraded_failure_pct'),
                'down_pct' => $settings->get('telegram.health.down_failure_pct'),
                'silent_minutes' => $settings->get('telegram.health.silent_inbound_minutes'),
            ],
            'staging' => ! app()->environment('production'),
            'windows' => app()->environment('production') ? [] : $this->openWindows(),
            'updates' => $updates,
        ]);
    }

    private function iso(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * F01's 12-hour in/out chart buckets, DB-time bucketing (C-03/R-19).
     *
     * @return list<array{hour: string, in: int, out: int}>
     */
    private function hourlyBuckets(string $botId): array
    {
        /** @var list<object{bucket: string, direction: string, n: int}> $rows */
        $rows = DB::select(
            "SELECT to_char(date_trunc('hour', m.created_at), 'HH24:00') AS bucket, m.direction, count(*) AS n
               FROM messages m
               JOIN conversations c ON c.id = m.conversation_id
              WHERE c.channel = 'telegram' AND c.channel_ref_id = ?
                AND m.created_at > clock_timestamp() - interval '12 hours'
              GROUP BY 1, 2",
            [$botId],
        );

        /** @var array<string, array<string, int>> $byHour */
        $byHour = [];
        foreach ($rows as $r) {
            $byHour[$r->bucket][$r->direction] = (int) $r->n;
        }

        $out = [];
        foreach ($byHour as $hour => $counts) {
            $out[] = ['hour' => $hour, 'in' => $counts['in'] ?? 0, 'out' => $counts['out'] ?? 0];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['hour'], $b['hour']));

        return $out;
    }
}
