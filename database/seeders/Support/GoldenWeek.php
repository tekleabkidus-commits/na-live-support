<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One week of a small invented company, Monday to Sunday, short enough to be added up by hand. Every number of the
 * dictionary has something in it to count and something it must leave out. `expected()` holds the answers; they were worked
 * out on paper from the lines of `live()`, never read from the program.
 *
 * Opening hours: Monday to Friday, 08:00 to 18:00.
 */
final class GoldenWeek
{
    public string $payments = '';

    public string $support = '';

    public string $paymentsQueue = '';

    public string $supportQueue = '';

    public string $team = '';

    public string $bot = '';

    public string $widget = '';

    public string $policy = '';

    public string $article = '';

    /** @var array<string, ReportTicket> */
    public array $tickets = [];

    /** @var array<string, string> */
    public array $chats = [];

    public function __construct(public readonly ReportWorld $world, public readonly string $abeba, public readonly string $biruk) {}

    public function live(): self
    {
        $w = $this->world;
        $on = static fn (int $day, string $time): string => $w->day($day, $time);
        $this->company();
        $abeba = $this->abeba;
        $biruk = $this->biruk;

        // ── 1 · Monday morning, everything as it should be: reply after 5 minutes, solved after 30 ──
        $c1 = $w->customer('One');
        $chat1 = $this->chats['one'] = $w->chat($c1, 'telegram', $this->bot);
        $w->message($on(0, '09:00:00'), $chat1, 'customer');
        $one = $this->tickets['one'] = $w->ticket($on(0, '09:00:00'), $chat1, ['department_id' => $this->payments, 'tags' => ['vip']])
            ->waits($on(0, '09:00:00'), $this->paymentsQueue)->assigned($on(0, '09:02:00'), $abeba)
            ->reply($on(0, '09:05:00'), $abeba)
            ->tell($on(0, '09:06:00'), 'macro.used', ['macro_id' => (string) Str::uuid7(), 'agent_id' => $abeba])
            ->tell($on(0, '09:00:10'), 'automation.rule.executed', ['rule_id' => (string) Str::uuid7(), 'matched' => true])
            ->tell($on(0, '09:00:11'), 'automation.rule.executed', ['rule_id' => (string) Str::uuid7(), 'matched' => false]) // looked at, did not run
            ->resolved($on(0, '09:30:00'), $abeba)->closed($on(1, '09:30:00'))
            ->sla($this->policy, 'Golden', 'first_response', $on(0, '09:00:00'), 600, met: $on(0, '09:05:00'))
            ->sla($this->policy, 'Golden', 'resolution', $on(0, '09:00:00'), 2000, met: $on(0, '09:30:00'), warned: $on(0, '09:25:00'))
            ->save();
        $w->event($on(0, '09:05:00'), 'kb.article.inserted_by_agent', ['article_id' => $this->article, 'version_id' => $this->article, 'conversation_id' => $chat1, 'agent_id' => $abeba]); // the reply carried the article
        $w->rating($on(0, '09:31:00'), $c1, $one->id, $chat1, 'human', 5, $on(0, '10:00:00'));

        // ── 2 · Monday evening: answered next morning, solved, opened again, solved again ──
        $c2 = $w->customer('Two');
        $chat2 = $this->chats['two'] = $w->chat($c2, 'telegram', $this->bot);
        $w->message($on(0, '17:50:00'), $chat2, 'customer', kind: 'photo');
        $w->message($on(2, '10:00:00'), $chat2, 'customer');
        $two = $this->tickets['two'] = $w->ticket($on(0, '17:50:00'), $chat2, ['department_id' => $this->payments])
            ->waits($on(0, '17:50:00'), $this->paymentsQueue)->assigned($on(0, '17:55:00'), $abeba)
            ->reply($on(1, '08:10:00'), $abeba)->resolved($on(1, '08:40:00'), $abeba)->reopened($on(2, '10:00:00'))
            ->reply($on(2, '10:30:00'), $abeba)->resolved($on(2, '11:00:00'), $abeba)
            ->sla($this->policy, 'Golden', 'first_response', $on(0, '17:50:00'), 600, met: $on(1, '08:10:00'), breached: $on(0, '18:00:00'), warned: $on(0, '17:58:00'))
            ->sla($this->policy, 'Golden', 'resolution', $on(0, '17:50:00'), 200_000, met: $on(2, '11:00:00'), pauses: [[$on(1, '08:40:00'), $on(1, '12:00:00'), 'pending_customer']])
            ->save();
        $w->rating($on(2, '11:05:00'), $c2, $two->id, $chat2, 'human', 3, $on(2, '12:00:00'));

        // ── 3 · Tuesday, Live Chat: the AI hands over, a person takes it ──
        $c3 = $w->customer('Three', 'am');
        $chat3 = $this->chats['three'] = $w->chat($c3, 'webchat', $this->widget);
        $w->event($on(1, '09:00:00'), 'kb.article.viewed', ['article_id' => $this->article, 'variant_id' => $this->article, 'version_id' => $this->article, 'language' => 'am', 'surface' => 'widget', 'conversation_id' => $chat3]);
        $w->message($on(1, '10:00:00'), $chat3, 'customer');
        $three = $this->tickets['three'] = $w->ticket($on(1, '10:01:00'), $chat3, ['department_id' => $this->support, 'priority' => 'high', 'source' => 'ai_handoff'])
            ->waits($on(1, '10:01:00'), $this->supportQueue)->assigned($on(1, '10:04:00'), $biruk)->reply($on(1, '10:06:00'), $biruk)
            ->escalated($on(1, '10:10:00'), 'supervisor_review')->resolved($on(1, '10:31:00'), $biruk)
            ->sla($this->policy, 'Golden', 'first_response', $on(1, '10:01:00'), 600, met: $on(1, '10:06:00'))
            ->save();
        $w->insert('report_wait_estimates', ['ticket_id' => $three->id, 'queue_id' => $this->supportQueue, 'band' => 'short', 'shown_at' => $w->when($three->id, 'ticket.waiting')]);
        $w->decision($on(1, '10:01:00'), $chat3, 'chatbot', 'chatbot_turn', 'handoff', ['ticket_id' => $three->id, 'confidence' => 0.30, 'latency_ms' => 2000, 'outcome' => null, 'response_payload' => ['handoff_reason' => 'customer_request']]);
        $w->rating($on(1, '10:32:00'), $c3, $three->id, $chat3, 'human', null); // asked, never answered

        // ── 4 · Wednesday, Live Chat: told "medium", waited an hour; still open on Sunday ──
        $chat4 = $this->chats['four'] = $w->chat($w->customer('Four'), 'webchat', $this->widget);
        $w->message($on(2, '09:00:00'), $chat4, 'customer');
        $four = $this->tickets['four'] = $w->ticket($on(2, '09:00:00'), $chat4, ['department_id' => $this->support])
            ->waits($on(2, '09:00:00'), $this->supportQueue)
            ->tell($on(2, '09:40:00'), 'routing.starvation_boosted', ['queue_id' => $this->supportQueue])
            ->assigned($on(2, '10:00:00'), $biruk)->reply($on(2, '10:10:00'), $biruk)
            ->transferred($on(2, '10:20:00'), $this->payments, $biruk)
            ->tell($on(2, '12:00:00'), 'rescue.flagged', ['reason' => 'heartbeat_lost', 'user_id' => $biruk])
            ->save();
        $w->insert('report_wait_estimates', ['ticket_id' => $four->id, 'queue_id' => $this->supportQueue, 'band' => 'medium', 'shown_at' => $w->when($four->id, 'ticket.waiting')]);

        // ── 5 · spam: no number may know it ──
        $chat5 = $this->chats['spam'] = $w->chat($w->customer('Spam'), 'telegram', $this->bot);
        $w->message($on(3, '09:00:00'), $chat5, 'customer');
        $this->tickets['spam'] = $w->ticket($on(3, '09:00:00'), $chat5, ['department_id' => $this->payments])
            ->waits($on(3, '09:00:00'), $this->paymentsQueue)->assigned($on(3, '09:01:00'), $abeba)->reply($on(3, '09:02:00'), $abeba)->spam($on(3, '09:03:00'))->save();

        // ── 6 · the same matter twice: merged into the first ticket ──
        $this->tickets['merged'] = $w->ticket($on(0, '09:10:00'), $w->chat($c1, 'telegram', $this->bot), ['department_id' => $this->payments])->mergedInto($on(0, '09:20:00'), $one, $abeba)->save();

        // ── 7 · Friday: waits in the queue over the weekend; came back after an SMS ──
        $c7 = $w->customer('Seven');
        $chat7 = $this->chats['seven'] = $w->chat($c7, 'telegram', $this->bot);
        $w->message($on(4, '16:00:00'), $chat7, 'customer');
        $w->message($on(4, '16:05:00'), $chat7, 'system', state: 'failed_final', more: ['delivery_error' => ['reason' => 'blocked_by_user']]);
        $w->message($on(5, '10:00:00'), $chat7, 'customer');
        $this->tickets['seven'] = $w->ticket($on(4, '16:00:00'), $chat7, ['department_id' => $this->payments])->waits($on(4, '16:00:00'), $this->paymentsQueue)->save();

        // ── 8, 9 · Saturday: two opened by hand; the first customer is here again five days after "solved" ──
        $this->tickets['again'] = $w->ticket($on(5, '09:00:00'), $chat1, ['department_id' => $this->payments])->assigned($on(5, '09:00:30'), $abeba)->save();
        $this->tickets['nine'] = $w->ticket($on(5, '09:05:00'), $w->chat($w->customer('Nine'), 'telegram', $this->bot), ['department_id' => $this->payments])->assigned($on(5, '09:05:30'), $abeba)->save();

        $this->ai($on);
        $this->sms($on, $chat7, $c7);
        $this->platform($on, $c1, $chat1);

        return $this;
    }

    private function company(): void
    {
        $w = $this->world;
        $w->insert('business_calendars', ['name' => 'Golden hours', 'timezone' => $w->zone, 'is_tenant_default' => true, 'created_at' => $w->at($w->day(-7)),
            'weekdays' => array_fill_keys(['1', '2', '3', '4', '5'], [['open' => '08:00', 'close' => '18:00']])]);
        [$this->payments, $this->paymentsQueue] = $w->department('Payments', 4);
        [$this->support, $this->supportQueue] = $w->department('Support', 4);
        $this->team = $w->team('Golden team');
        foreach ([[$this->abeba, $this->paymentsQueue], [$this->biruk, $this->supportQueue]] as [$person, $queue]) {
            $w->membership($this->team, $person, $w->day(-30));
            $w->insert('queue_members', ['queue_id' => $queue, 'user_id' => $person, 'kind' => 'direct']);
        }
        $this->policy = $w->insert('sla_policies', ['name' => 'Golden', 'position' => 1, 'clock_mode' => 'calendar']);
        $this->bot = $w->insert('telegram_bots', ['telegram_bot_id' => random_int(1_000_000, 9_999_999_999), 'username' => 'fixture_golden_'.Str::lower(Str::random(8)), 'display_name' => 'Golden bot', 'created_at' => $w->at($w->day(0))]);
        $key = $w->insert('tenant_keys', ['kind' => 'widget', 'prefix' => 'fx_'.Str::random(8), 'hash' => hash('sha256', Str::random(20)), 'label' => 'Golden widget']);
        $this->widget = $w->insert('widgets', ['key_id' => $key, 'name' => 'Golden site']);
        $category = $w->insert('kb_categories', ['depth' => 1, 'name' => ['en' => 'Golden'], 'slug' => 'golden-'.Str::lower(Str::random(6))]);
        $this->article = $w->insert('kb_articles', ['category_id' => $category, 'source_language' => 'en', 'created_by' => $this->abeba]);
    }

    /** @param callable(int, string): string $on */
    private function ai(callable $on): void
    {
        $w = $this->world;
        // Thursday: solved, and the customer was content.
        $c = $w->customer('Eight', createdAt: $on(3, '11:00'));
        $chat = $this->chats['eight'] = $w->chat($c, 'telegram', $this->bot);
        $w->message($on(3, '12:00:00'), $chat, 'customer');
        $w->message($on(3, '12:05:00'), $chat, 'ai');
        $w->event($on(3, '12:05:00'), 'kb.article.cited_by_ai', ['article_id' => $this->article, 'variant_id' => $this->article, 'version_id' => $this->article, 'conversation_id' => $chat, 'decision_id' => null]);
        $w->decision($on(3, '12:05:00'), $chat, 'chatbot', 'chatbot_turn', 'resolve', ['confidence' => 0.92, 'latency_ms' => 1000, 'outcome' => 'resolved', 'tokens_in' => 1000, 'tokens_out' => 500, 'intent' => 'deposits']);
        $w->rating($on(3, '12:06:00'), $c, null, $chat, 'ai', 4);
        // Thursday: "solved", but the customer had to come back a day later.
        $c = $w->customer('Ten', createdAt: $on(3, '11:30'));
        $chat = $this->chats['ten'] = $w->chat($c, 'telegram', $this->bot);
        $w->message($on(3, '13:00:00'), $chat, 'customer');
        $w->decision($on(3, '13:00:30'), $chat, 'chatbot', 'chatbot_turn', 'resolve', ['confidence' => 0.80, 'latency_ms' => 3000, 'outcome' => 'resolved_then_reopened', 'tokens_in' => 500]);
        $w->rating($on(3, '13:01:00'), $c, null, $chat, 'ai', 2);
        $w->message($on(4, '13:00:00'), $chat, 'customer');
        $w->decision($on(4, '13:01:00'), $chat, 'chatbot', 'chatbot_turn', 'answer'); // and then nothing for a day
        // The help for people.
        $reply = DB::connection('pgsql_platform')->table('messages')->where('conversation_id', $this->chats['one'])->where('author_type', 'agent')->value('id');
        $w->decision($on(0, '09:04:00'), $this->chats['one'], 'copilot', 'draft_reply', 'answer', ['outcome' => 'inserted_edited', 'outcome_meta' => ['message_id' => $reply]]);
        $w->decision($on(1, '08:05:00'), $this->chats['two'], 'copilot', 'draft_reply', 'low_confidence_locked');
        $w->decision($on(0, '09:00:01'), $this->chats['one'], 'supervisor', 'classify_message', null, ['intent' => 'deposits']);
        $w->decision($on(0, '17:50:01'), $this->chats['two'], 'supervisor', 'classify_message', null, ['intent' => 'withdrawals']);
        $w->event($on(2, '08:00:00'), 'ai.anomaly.detected', ['decision_id' => null, 'kind' => 'volume', 'intent' => 'all']);
        $w->event($on(2, '08:30:00'), 'ai.provider.health_changed', ['provider' => 'fixture', 'status' => 'degraded']);
    }

    /** @param callable(int, string): string $on */
    private function sms(callable $on, string $chat, string $customer): void
    {
        $w = $this->world;
        $gateway = $w->insert('sms_gateways', ['name' => 'Golden gateway', 'driver' => 'http_generic']);
        /** @param array<string, mixed> $row */
        $send = function (string $at, string $state, array $row) use ($w, $gateway): void {
            /** @var array<string, mixed> $row */
            $w->sms($at, $state, $row + ['gateway_id' => $gateway]);
        };
        $sent = fn (string $at): array => ['sent_at' => $w->at($at), 'cost_currency' => 'ETB'];
        $send($on(1, '12:00:00'), 'delivered', $sent($on(1, '12:00:00')) + ['delivered_at' => $w->at($on(1, '12:00:10')), 'segments' => 1, 'cost_amount' => 0.5, 'raw_dlrs' => [['status' => 'delivered']]]);
        $send($on(4, '20:00:00'), 'delivered', $sent($on(4, '20:00:00')) + ['delivered_at' => $w->at($on(4, '20:00:30')), 'segments' => 2, 'cost_amount' => 1, 'raw_dlrs' => [['status' => 'delivered']],
            'event' => 'window_reengagement', 'lane' => 'sms-reengagement', 'conversation_id' => $chat, 'customer_id' => $customer]);
        $send($on(2, '12:00:00'), 'undelivered', $sent($on(2, '12:00:00')) + ['segments' => 1, 'cost_amount' => 0.5, 'raw_dlrs' => [['status' => 'undelivered'], ['status' => 'contradiction_delivered']]]);
        $send($on(3, '12:00:00'), 'expired', $sent($on(3, '12:00:00')) + ['segments' => 1, 'cost_amount' => 0.5]);
        $send($on(3, '13:00:00'), 'failed', ['fail_reason' => 'no_route']);
        $send($on(3, '14:00:00'), 'skipped', ['skip_reason' => 'duplicate']);
        $send($on(3, '15:00:00'), 'delivered', $sent($on(3, '15:00:00')) + ['segments' => 9, 'cost_amount' => 9, 'is_test' => true]); // somebody tried a template
        $w->event($on(3, '16:00:00'), 'sms.optout.added', ['phone_hash' => null, 'source' => 'inbound_stop', 'customer_id' => $customer]);
        $w->event($on(3, '17:00:00'), 'sms.gateway.health_changed', ['gateway_id' => $gateway, 'old_health' => 'healthy', 'new_health' => 'degraded']);
    }

    /** @param callable(int, string): string $on */
    private function platform(callable $on, string $customer, string $chat): void
    {
        $w = $this->world;
        foreach (['08:00:00', '08:01:00', '08:02:00'] as $time) {
            $w->event($on(0, $time), 'auth.login.succeeded', ['user_id' => $this->abeba]);
        }
        $w->event($on(0, '07:59:00'), 'auth.login.failed', ['reason' => 'bad_credentials']);
        $w->event($on(1, '12:00:00'), 'rbac.highrisk.granted', ['permission' => 'tickets.export']);
        $w->event($on(1, '13:00:00'), 'automation.loop_guard.tripped', ['guard' => 'per_ticket', 'rule_id' => null, 'ticket_id' => null]);
        $w->event($on(1, '14:00:00'), 'transcript.exported', ['format' => 'pdf', 'conversation_id' => $chat]);
        $w->event($on(1, '15:00:00'), 'retention.completed', []);
        $w->event($on(1, '16:00:00'), 'customer.merged', ['source_customer_id' => null, 'target_customer_id' => $customer]);
        $w->event($on(1, '17:00:00'), 'routing.no_skill_match', ['queue_id' => $this->supportQueue, 'ticket_id' => null, 'required_language' => 'om']);
        foreach ([1, 2] as $day) {
            $w->event($on($day, '18:00:00'), 'telegram.window.expired', ['conversation_id' => $chat, 'expires_at' => null]);
        }
        $w->event($on(3, '18:00:00'), 'telegram.window.calibrated', ['conversation_id' => $chat, 'connection_id' => null]);
        $w->event($on(3, '19:00:00'), 'telegram.bot_blocked', ['bot_id' => $this->bot, 'customer_id' => $customer]);
        $w->event($on(1, '00:00:00'), 'channel.health.changed', ['channel' => 'telegram', 'channel_ref_id' => $this->bot, 'status' => 'down', 'previous' => 'healthy']);
        $w->event($on(1, '12:00:00'), 'channel.health.changed', ['channel' => 'telegram', 'channel_ref_id' => $this->bot, 'status' => 'healthy', 'previous' => 'down']);

        $w->insert('widget_health_counters', ['widget_id' => $this->widget, 'day' => $on(1, ''), 'loads' => 100, 'opens' => 40, 'errors' => 3, 'mount_fail_csp' => 2, 'proactive_shown' => 10, 'proactive_accepted' => 4]);

        foreach (['widget', 'widget'] as $surface) {
            $w->event($on(4, '09:00:00'), 'kb.article.viewed', ['article_id' => $this->article, 'variant_id' => $this->article, 'version_id' => $this->article, 'language' => 'en', 'surface' => $surface, 'conversation_id' => null]);
        }
        $variant = $w->insert('kb_article_variants', ['article_id' => $this->article, 'language' => 'en', 'title' => 'Golden article', 'slug' => 'golden-'.Str::lower(Str::random(6))]);
        foreach ([1, 1, -1] as $score) {
            $vote = $w->insert('kb_feedback', ['article_id' => $this->article, 'variant_id' => $variant, 'source' => 'widget', 'visitor_hash' => Str::random(16), 'score' => $score, 'created_at' => $w->at($on(4, '10:00:00')), 'updated_at' => $w->at($on(4, '10:00:00'))]);
            $w->event($on(4, '10:00:00'), 'kb.feedback.received', ['article_id' => $this->article, 'variant_id' => $variant, 'feedback_id' => $vote, 'source' => 'widget', 'score' => $score]);
        }
        $w->insert('kb_feedback', ['article_id' => $this->article, 'variant_id' => $variant, 'source' => 'staff', 'staff_id' => $this->abeba, 'score' => 1, 'created_at' => $w->at($on(4, '10:00:00')), 'updated_at' => $w->at($on(4, '10:00:00'))]); // our own people's votes are not the readers'
        $w->event($on(4, '11:00:00'), 'kb.feedback.anomaly', ['article_id' => $this->article]);

        $w->insert('personal_access_tokens', ['tokenable_type' => 'user', 'tokenable_id' => $this->abeba, 'name' => 'Golden key', 'token' => hash('sha256', Str::random(20)), 'created_at' => $w->at($on(-120, '10:00'))]);
        foreach ([1, 2] as $n) {
            $w->insert('audit_log', ['action_key' => 'fixture.golden', 'entity' => 'fixture', 'actor_type' => 'system', 'payload' => ['n' => $n], 'occurred_at' => $w->at($on(2, '10:00:00'))]);
        }
    }

    /** The day whose counter of refused rights the test sets: TenantCache, `metrics:rbac_denied:{day}` = 7. */
    public function deniedOn(): string
    {
        return $this->world->day(2, '');
    }

    /**
     * What the week adds up to, by key.
     *
     * @return array<string, float|int|null>
     */
    public static function expected(): array
    {
        $two = 148_200; // ticket 2: Monday 17:50 to Wednesday 11:00

        return [
            // Agent. Handled: 1 and 2 by Abeba, 3 and 4 by Biruk; the spam reply does not count.
            'agent.handled' => 4, 'agent.resolved' => 4, 'agent.reopen_rate' => 25, 'agent.escalated' => 1,
            'tickets.frt.median' => (300 + 4200) / 2, 'tickets.frt.p90' => 51_600, 'tickets.frt.avg' => (300 + 51_600 + 300 + 4200) / 4,
            'tickets.frt_bh.median' => (300 + 1200) / 2, 'tickets.frt_bh.p90' => 4200, 'tickets.frt_bh.avg' => (300 + 1200 + 300 + 4200) / 4, // ticket 2: ten minutes on Monday, ten on Tuesday
            'agent.response_time.median' => 1800, 'agent.response_time.p90' => 51_600, 'agent.response_time.avg' => (300 + 51_600 + 1800 + 360 + 4200) / 5,
            'tickets.resolution_time.median' => 1800, 'tickets.resolution_time.p90' => $two, 'tickets.resolution_time.avg' => (1800 + $two + 1800) / 3,
            'tickets.resolution_time_bh.median' => 1800, 'tickets.resolution_time_bh.p90' => 600 + 36_000 + 10_800, 'tickets.resolution_time_bh.avg' => (1800 + 47_400 + 1800) / 3,
            'csat.human.avg' => 4, 'csat.human.count' => 2, 'agent.ai_assist_rate' => 20, 'agent.ai_assists' => 1,
            'agent.active_time' => 11 * 300, 'agent.tickets_per_active_hour' => 4 / (3300 / 3600), 'agent.macros_used' => 1,
            // Team and queue. In: 1, 2, 3, 4, 7. Out: all but 7, each to a person.
            'queue.volume_in' => 5, 'queue.volume_out' => 4, 'tickets.backlog' => 4, 'tickets.backlog_age' => 4,
            'team.utilisation' => 3 / 8 * 100, 'team.balance' => 2, 'queue.throughput' => 4 / 168,
            'queue.wait.median' => (180 + 300) / 2, 'queue.wait.p90' => 3600, 'queue.wait.avg' => (120 + 300 + 180 + 3600) / 4, 'queue.wait.max' => 3600,
            'queue.starved' => 1, 'queue.no_skill' => 1, 'tickets.rescued' => 1, 'tickets.transferred' => 1, 'automation.runs' => 1, 'tickets.merge_rate' => 1 / 8 * 100,
            // Customer. Opened: 1, 2, 3, 4, 6 (merged later, still a contact), 7, 8, 9.
            'tickets.created' => 8, 'tickets.closed' => 1, 'tickets.resolved' => 4, 'customers.repeat_rate' => 50, 'customers.repeats' => 2, 'customers.intents' => 2,
            'csat.distribution' => 4, 'csat.avg' => (5 + 3 + 4 + 2) / 4, 'csat.answer_rate' => 4 / 5 * 100,
            'kb.deflection_rate' => 50, 'kb.deflected' => 1, 'kb.views' => 3, 'kb.inserts' => 1, 'kb.helpful_rate' => 2 / 3 * 100, 'kb.vote_anomalies' => 1, 'customers.new' => 2, 'customers.merged' => 1,
            // AI: handed over, solved, solved and came back, and that second time silence.
            'ai.contacts' => 4, 'ai.resolution_rate' => 50, 'ai.reopen_rate' => 50, 'csat.ai.avg' => 3, 'csat.ai.count' => 2, 'ai.handoff_rate' => 25, 'ai.handoffs' => 1,
            'ai.confidence' => 3, 'ai.confidence_kept' => 1 / 3 * 100, 'ai.confidence_claimed' => (92 + 80 + 30) / 3, 'ai.unanswered' => 1,
            'ai.cost' => 5, 'ai.tokens' => 2000, 'ai.cost_per_resolution' => 2.5, 'ai.answer_time.median' => 2, 'ai.answer_time.p90' => 3, 'ai.anomalies' => 1, 'ai.provider_changes' => 1,
            // Telegram. Out: 1, 2 twice, the AI, and one that failed.
            'telegram.messages_in' => 8, 'telegram.messages_out' => 5, 'telegram.delivery_rate' => 80, 'telegram.failures' => 1, 'telegram.media' => 1, 'telegram.active_chats' => 9 / 7,
            'telegram.line_availability' => (1 - 12 / 168) * 100, 'telegram.windows_expired' => 2, 'telegram.reengagement_rate' => 100, 'telegram.windows_calibrated' => 1, 'telegram.blocked' => 1,
            // Live Chat
            'livechat.loads' => 100, 'livechat.opens' => 40, 'livechat.chats_started' => 2, 'livechat.ai_resolved' => 0, 'livechat.handoffs' => 1,
            'livechat.wait.median' => (180 + 3600) / 2, 'livechat.wait.p90' => 3600, 'livechat.wait_kept' => 50, 'livechat.error_rate' => 5, 'livechat.proactive_rate' => 40,
            // SMS. The template somebody tried is not in here.
            'sms.sent' => 4, 'sms.delivered' => 2, 'sms.undelivered' => 1, 'sms.expired' => 1, 'sms.failed' => 1, 'sms.delivery_rate' => 50, 'sms.cost' => 2.5, 'sms.cost_per_message' => 0.625, 'sms.segments' => 5,
            'sms.optout_rate' => 25, 'sms.skipped' => 1, 'sms.receipt_time.median' => 20, 'sms.receipt_time.p90' => 30, 'sms.receipts_missing' => 25, 'sms.contradictions' => 1,
            // SLA. Kept: 1 twice, the solution of 2, 3. Broken: the first reply of 2.
            'sla.attainment' => 80, 'sla.met' => 4, 'sla.breaches' => 1, 'sla.time_to_breach.median' => 600, 'sla.time_to_breach.p90' => 600, 'sla.warnings' => 2, 'sla.save_rate' => 50,
            'sla.pause_share' => 12_000 / (300 + 1800 + 600 + $two + 300) * 100, 'sla.pause_time' => 12_000,
            // Platform
            'signin.failure_rate' => 25, 'signin.failures' => 1, 'rights.high_risk' => 1, 'rights.denied' => 7, 'tokens.unused' => 1, 'audit.volume' => 2, 'automation.guarded' => 1,
            'exports.transcripts' => 1, 'retention.runs' => 1, 'sms.gateway_changes' => 1,
        ];
    }

    /** The price list `ai.cost` is worked out with: 1000 in and 500 out cost 4, 500 in cost 1. */
    public const RATE_CARD = ['fixture' => ['input_per_1k' => 2, 'output_per_1k' => 4, 'currency' => 'ETB']];
}
