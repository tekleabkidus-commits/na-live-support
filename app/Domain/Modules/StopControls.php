<?php

declare(strict_types=1);

namespace App\Domain\Modules;

use App\Domain\Ai\KillSwitch\KillSwitches;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Flags\FeatureRegistry;
use App\Support\Settings\LocalTime;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;

/**
 * Everything that can be stopped, on one page (Doc 16 §8, AC-10; Doc 12 R-04; B6-S16): the AI
 * switches of Doc 09, the pause of the rules, the hold on everything that goes out, and the
 * channels. This class moves none of them itself except the hold; each keeps its own writer,
 * its own permission and its own audit entry.
 */
final class StopControls
{
    /** Any one of them opens the page; each moves its own control (B6-S16). */
    public const RIGHTS = ['features.toggle', 'ai.killswitch', 'settings.edit'];

    private const HOLD = 'messaging.hold_all_sends';

    private const AI = ['chatbot' => 'ai_chatbot.enabled', 'copilot' => 'ai_copilot.enabled'];

    private const LOG_DAYS = 30;

    public function __construct(
        private readonly KillSwitches $killSwitches,
        private readonly ModuleSwitches $switches,
        private readonly ModuleCatalog $catalog,
        private readonly ModuleUsage $usage,
        private readonly ParkedWork $parked,
        private readonly SwitchBoard $board,
        private readonly FeatureRegistry $flags,
        private readonly SettingsRepository $settings,
        private readonly AuditLogger $audit,
        private readonly LocalTime $time,
    ) {}

    /** How many things are stopped: the number on the ◼ button of every Backoffice page. */
    public function active(): int
    {
        $off = array_filter($this->killSwitches->bannerState(), static fn (array $row): bool => isset(self::AI[$row['surface']]) && $row['channel'] === null);
        $stopped = count($off) + ($this->flags->active('automation.rules_pause') ? 1 : 0) + ($this->settings->get(self::HOLD) === true ? 1 : 0);
        foreach ($this->channels() as $module) {
            $stopped += $this->flags->active($module) ? 0 : 1;
        }

        return $stopped;
    }

    /**
     * @param  array<string, bool>  $can  what this person may move: 'features.toggle', 'ai.killswitch', 'settings.edit'
     * @return array<string, mixed>
     */
    public function page(array $can): array
    {
        // The AI and the sending are stopped elsewhere, so this page opens even while the switches are away.
        $away = $this->board->storeAway() !== null;
        $history = $away ? [] : $this->switches->history();
        $waiting = $this->parked->counts();
        $controls = [...$this->aiControls($can['ai.killswitch'] ?? false), $this->rules(! $away && ($can['features.toggle'] ?? false), $history, $waiting), $this->sends($can['settings.edit'] ?? false)];

        return [
            'controls' => $controls,
            'modules' => array_map(fn (string $module): array => $this->channel($module, ! $away && ($can['features.toggle'] ?? false), $history, $waiting), array_values(array_diff($this->catalog->modules(), $this->channels()))),
            'channels' => array_map(fn (string $module): array => $this->channel($module, ! $away && ($can['features.toggle'] ?? false), $history, $waiting), $this->channels()),
            'stopped' => count(array_filter($controls, static fn (array $c): bool => $c['stopped'] === true)) + count(array_filter($this->channels(), fn (string $m): bool => ! $this->flags->active($m))),
            'log' => $this->log(),
        ];
    }

    /** The hold on everything that goes out. One transaction: the setting with its entry, and the reason. */
    public function hold(bool $held, string $actorId, ?string $reason): bool
    {
        if (($this->settings->get(self::HOLD) === true) === $held) {
            return false;
        }
        $this->settings->set(self::HOLD, $held, actorId: $actorId);
        $this->audit->record('messaging.hold_all.changed', 'stop_control', null, AuditActor::Staff, ['held' => $held, 'reason' => $reason], actorId: $actorId);

        return true;
    }

    /** @return list<string> the customer channels, and SMS, which only sends */
    private function channels(): array
    {
        return [...$this->catalog->customerChannels(), 'sms.enabled'];
    }

    /** @return list<array<string, mixed>> */
    private function aiControls(bool $may): array
    {
        $grid = $this->killSwitches->grid();
        $controls = [];
        foreach (self::AI as $surface => $module) {
            $whole = null;
            $places = 0;
            foreach ($grid as $row) {
                if ($row['surface'] === $surface && $row['is_off']) {
                    $row['channel'] === null ? $whole = $row : $places++;
                }
            }
            $figures = $this->usage->of($module);
            $numbers = [
                'per_day' => number_format($figures['per_day'] ?? 0),
                'count' => number_format($figures['week'] ?? 0),
                'agents' => number_format($surface === 'chatbot' ? $this->agentsWorking() : 0),
            ];
            $since = $whole['flipped_at'] ?? null;
            $effect = $since === null ? 0 : ($surface === 'chatbot' ? DB::table('messages')->where('direction', 'in')->where('created_at', '>=', $since)->count() : 0);
            $controls[] = $this->control($surface, 'ai', $may, $whole !== null, $since, $whole['flipped_by_name'] ?? null, $whole['reason'] ?? null, $numbers, $effect)
                + ['partial' => $places === 0 ? null : trans_choice('flags.stops.partial', $places, ['count' => $places]), 'module_off' => $this->flags->active($module) ? null : (string) __('flags.stops.module_off', ['module' => $this->board->name($module)])];
        }

        return $controls;
    }

    /**
     * @param  array<string, array{is_on: bool, changed_at: string, changed_by: ?string, reason: ?string, cascade_from: ?string}>  $history
     * @param  array<string, int>  $waiting
     * @return array<string, mixed>
     */
    private function rules(bool $may, array $history, array $waiting): array
    {
        $stopped = $this->flags->active('automation.rules_pause');
        $last = $history['automation.rules_pause'] ?? null;
        $figures = $this->usage->of('automation.enabled');

        return $this->control('rules', 'automation', $may, $stopped, $last['changed_at'] ?? null, $last['changed_by'] ?? null, $last['reason'] ?? null, [
            'count' => number_format($figures['rules'] ?? 0), 'per_day' => number_format($figures['per_day'] ?? 0),
        ], $waiting['automation.rules_pause'] ?? 0)
            + ['partial' => null, 'module_off' => $this->flags->active('automation.enabled') ? null : (string) __('flags.stops.module_off', ['module' => $this->board->name('automation.enabled')])];
    }

    /** @return array<string, mixed> */
    private function sends(bool $may): array
    {
        $stopped = $this->settings->get(self::HOLD) === true;
        /** @var object{at: string, name: ?string, payload: string}|null $last */
        $last = $stopped ? DB::table('audit_log as l')->leftJoin('users as u', 'u.id', '=', 'l.actor_id')->where('l.action_key', 'messaging.hold_all.changed')
            ->orderByDesc('l.id')->first([DB::raw('l.occurred_at::text AS at'), 'u.name', 'l.payload']) : null;
        $reason = $last === null ? null : data_get(json_decode($last->payload, true), 'reason');
        $waiting = $stopped ? DB::table('messages')->where('direction', 'out')->where('delivery_state', 'queued')->count() + DB::table('sms_messages')->where('state', 'held')->count() : 0;
        $control = $this->control('sends', 'outgoing', $may, $stopped, $last->at ?? null, $last->name ?? null, is_string($reason) ? $reason : null, [], $waiting);

        // B6-S16's own question: what nobody thinks of at two in the morning, and everybody asks about at nine.
        $people = DB::table('conversations')->whereNotNull('open_ticket_id')->whereNotNull('last_customer_message_at')
            ->whereRaw('(last_outbound_at IS NULL OR last_outbound_at < last_customer_message_at)')->count();
        $soon = DB::table('conversations')->whereNotNull('open_ticket_id')->where('reply_window_state', '<>', 'expired')
            ->whereRaw("reply_window_expires_at BETWEEN clock_timestamp() AND clock_timestamp() + interval '1 hour'")->count();
        $control['costs'] = [
            trans_choice('flags.stops.sends.cost', $people, ['count' => number_format($people)]),
            $soon === 0 ? (string) __('flags.stops.sends.cost_window') : trans_choice('flags.stops.sends.cost_window_count', $soon, ['count' => number_format($soon)]),
        ];
        $control['kept'] = (string) __('flags.stops.sends.kept');

        return $control + ['partial' => null, 'module_off' => null];
    }

    /**
     * @param  array<string, string>  $numbers
     * @return array<string, mixed>
     */
    private function control(string $id, string $area, bool $may, bool $stopped, ?string $since, ?string $by, ?string $reason, array $numbers, int $effect): array
    {
        $t = static fn (string $key): string => (string) __("flags.stops.{$id}.{$key}", $numbers);

        return [
            'id' => $id,
            'area' => (string) __('flags.stops.'.$area),
            'may' => $may,
            'stopped' => $stopped,
            'name' => $t('name'), 'title' => $t('title'), 'body' => $t('body'),
            'figure' => (string) __('flags.stops.now', ['figure' => $t('figure')]),
            'stop' => $t('stop'), 'resume' => $t('resume'), 'confirm' => $t('confirm'), 'yes' => $t('yes'),
            'costs' => [$t('cost')],
            'kept' => (string) __('flags.stops.kept'),
            'since' => $stopped && $since !== null ? (string) __($id === 'sends' ? 'flags.stops.held_since' : 'flags.stops.since', ['name' => $t('name'), 'time' => $this->time->clock($since)]) : null,
            'by' => $stopped && $since !== null ? ($by === null ? (string) __('flags.stops.by_system', ['ago' => $this->time->age($since)]) : (string) __('flags.stops.by', ['person' => $by, 'ago' => $this->time->age($since)])) : null,
            'why' => $stopped && $reason !== null && $reason !== '' ? (string) __('flags.stops.why', ['reason' => $reason]) : null,
            'effect' => $stopped ? trans_choice("flags.stops.{$id}.effect", $effect, ['count' => number_format($effect)]) : null,
        ];
    }

    /**
     * @param  array<string, array{is_on: bool, changed_at: string, changed_by: ?string, reason: ?string, cascade_from: ?string}>  $history
     * @param  array<string, int>  $waiting
     * @return array<string, mixed>
     */
    private function channel(string $module, bool $may, array $history, array $waiting): array
    {
        $on = $this->flags->active($module);
        $last = $history[$module] ?? null;
        $held = $waiting[$module] ?? 0;

        return [
            'key' => $module,
            'name' => $this->board->name($module),
            'on' => $on,
            'may' => $may,
            'figure' => $this->board->figure($module),
            'since' => ! $on && $last !== null ? (string) __('flags.stops.since', ['name' => $this->board->name($module), 'time' => $this->time->clock($last['changed_at'])]) : null,
            'by' => ! $on && $last !== null && $last['changed_by'] !== null ? (string) __('flags.stops.by', ['person' => $last['changed_by'], 'ago' => $this->time->age($last['changed_at'])]) : null,
            'why' => ! $on && ($last['reason'] ?? null) !== null ? (string) __('flags.stops.why', ['reason' => $last['reason']]) : null,
            'waiting' => $held === 0 ? null : trans_choice($module === 'telegram.enabled' ? 'flags.waiting.telegram' : 'flags.waiting.other', $held, ['count' => number_format($held)]),
            'confirm' => $may ? $this->board->confirm($module, ! $on) : null,
        ];
    }

    private function agentsWorking(): int
    {
        return DB::table('agent_statuses')->where('status', 'online')->count();
    }

    /**
     * The record of the last thirty days, newest first (B6-S16 P04): "the morning after should
     * read itself". Read from the audit log, so it cannot say anything that log does not.
     *
     * @return list<array{at: string, what: string, why: ?string, who: string}>
     */
    private function log(): array
    {
        $out = [];
        /** @var object{action_key: string, payload: string, at: string, name: ?string} $row */
        foreach (DB::table('audit_log as l')->leftJoin('users as u', 'u.id', '=', 'l.actor_id')
            ->whereIn('l.action_key', ['features.toggled', 'ai.killswitch.changed', 'messaging.hold_all.changed'])
            ->whereRaw('l.occurred_at > clock_timestamp() - make_interval(days => ?)', [self::LOG_DAYS])
            ->orderByDesc('l.id')->limit(20)->get(['l.action_key', 'l.payload', DB::raw('l.occurred_at::text AS at'), 'u.name']) as $row) {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($row->payload, true);
            [$name, $stopped] = $this->said($row->action_key, $payload);
            $reason = $payload['reason'] ?? null;
            $out[] = [
                'at' => $this->time->stamp($row->at), 'sort' => $row->at,
                'what' => (string) __($stopped ? 'flags.stops.log_stopped' : 'flags.stops.log_resumed', ['name' => $name]),
                'why' => is_string($reason) && $reason !== '' ? $reason : null,
                'who' => $row->name ?? (string) __('flags.stops.log_auto'),
            ];
        }
        /** @var object{at: string} $alert */
        foreach (DB::table('events')->where('name', 'ai.anomaly.detected')->whereRaw('occurred_at > clock_timestamp() - make_interval(days => ?)', [self::LOG_DAYS])
            ->orderByDesc('occurred_at')->limit(3)->get([DB::raw('occurred_at::text AS at')]) as $alert) {
            $out[] = ['at' => $this->time->stamp($alert->at), 'sort' => $alert->at, 'what' => (string) __('flags.stops.log_anomaly'), 'why' => null, 'who' => (string) __('flags.stops.log_auto')];
        }
        usort($out, static fn (array $a, array $b): int => $b['sort'] <=> $a['sort']);

        return array_map(static fn (array $row): array => ['at' => $row['at'], 'what' => $row['what'], 'why' => $row['why'], 'who' => $row['who']], $out);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: bool}
     */
    private function said(string $action, array $payload): array
    {
        if ($action === 'messaging.hold_all.changed') {
            return [(string) __('flags.stops.sends.name'), $payload['held'] === true];
        }
        if ($action === 'ai.killswitch.changed') {
            $surface = is_string($payload['surface'] ?? null) ? $payload['surface'] : '';
            $name = isset(self::AI[$surface]) ? (string) __("flags.stops.{$surface}.name") : $surface;
            $new = is_array($payload['new'] ?? null) ? $payload['new'] : [];

            return [$name, ($new['is_off'] ?? false) === true];
        }
        $key = is_string($payload['key'] ?? null) ? $payload['key'] : '';
        $isStop = ($this->catalog->entry($key)['kind'] ?? null) === 'stop';

        return [$key === 'automation.rules_pause' ? (string) __('flags.stops.rules.name') : $this->board->name($key), ($payload['new_value'] ?? null) === $isStop];
    }
}
