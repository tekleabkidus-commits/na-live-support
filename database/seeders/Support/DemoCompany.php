<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Three months of an invented support centre, for looking at the reports the way they look in real life (Doc 15 FR-07):
 * quiet nights, slow Sundays, one match day with twice the work, one day on which an SMS gateway and a bot fail.
 *
 * It writes only what the living system writes (tickets, messages, decisions, events), never a number of a report, so
 * every number on a page is the sum of rows that can be opened. The dice are loaded: the same seed throws the same past.
 * People, phone numbers and texts are invented (CLAUDE.md §8).
 */
final class DemoCompany
{
    public const DAYS = 92;

    /** How much of a day's work falls into each hour, midnight first. */
    private const HOURS = [8, 5, 3, 2, 2, 3, 7, 15, 30, 45, 52, 50, 40, 38, 42, 44, 48, 53, 60, 64, 60, 46, 30, 16];

    /** Monday first. */
    private const WEEK = [1.10, 1.02, 1.00, 1.04, 1.12, 0.72, 0.58];

    private const TOPICS = ['deposits' => 34, 'withdrawals' => 24, 'verification' => 12, 'bonuses' => 10, 'betting_rules' => 8, 'technical' => 8, 'complaint' => 2, 'rg_risk' => 2];

    private const SUBJECTS = [
        'deposits' => ['Deposit not credited', 'ተቀማጭ አልገባም', 'Deposit went in twice', 'Wrong amount credited'],
        'withdrawals' => ['Withdrawal delayed', 'ገንዘብ ማውጣት ዘገየ', 'Withdrawal refused', 'Change of payout account'],
        'verification' => ['ID check takes too long', 'የመለያ ማረጋገጫ ዘገየ', 'Name does not match'],
        'bonuses' => ['Bonus not applied', 'ቦነስ አልተጨመረም'], 'betting_rules' => ['How is a void match paid?', 'የውርርድ ሕግ ጥያቄ'],
        'technical' => ['App does not open', 'መተግበሪያው አይከፈትም', 'Password reset'], 'complaint' => ['Complaint about an answer'], 'rg_risk' => ['Wants a break from betting'],
    ];

    /** @var array<string, array{department: string, queue: string, agents: list<string>}> where a topic goes */
    private array $desks = [];

    /** @var array<string, array{id: string, name: string}> */
    private array $policies = [];

    /** @var list<array{channel: string, ref: string, connection: ?string, weight: int}> */
    private array $doors = [];

    /** @var array<string, list<array{customer: string, chat: string, language: string, free: int}>> who wrote through a door before */
    private array $known = [];

    /** @var array<string, string> */
    private array $articles = [];

    /** @var array<string, string> */
    private array $variants = [];

    /** @var list<string> */
    private array $macros = [];

    /** @var list<string> */
    private array $rules = [];

    /** @var array<string, string> */
    private array $templates = [];

    /** @var list<array{id: string, price: float}> */
    private array $gateways = [];

    /** @var array<string, float> 1 = as fast as the average */
    private array $pace = [];

    private readonly Randomizer $dice;

    private readonly DateTimeZone $zone;

    private readonly int $first;

    private int $people = 0;

    /** @param array<string, list<string>> $agents people by desk: payments, verification, bets, technical */
    public function __construct(private readonly ReportWorld $world, private readonly array $agents, private readonly string $author, private readonly int $now, int $seed = 15)
    {
        $this->dice = new Randomizer(new Mt19937($seed));
        $this->zone = new DateTimeZone($world->zone);
        $this->first = (new DateTimeImmutable('@'.$now))->setTimezone($this->zone)->modify('midnight -'.(self::DAYS - 1).' days')->getTimestamp();
    }

    /** @return array<string, string> the desks' departments by their short name */
    public function build(): array
    {
        $this->company();
        $this->lines();
        $this->library();
        $this->phones();
        for ($day = 0; $day < self::DAYS; $day++) {
            $this->oneDay($day);
        }

        return array_map(static fn (array $desk): string => $desk['department'], $this->desks);
    }

    private function oneDay(int $day): void
    {
        $midnight = $this->first + $day * 86_400;
        $weekday = (int) (new DateTimeImmutable('@'.($midnight + 43_200)))->setTimezone($this->zone)->format('N');
        $match = $day === self::DAYS - 25; // the cup final: twice the work, and it shows in the waits
        $rush = $match ? 2.1 : ($day === self::DAYS - 9 ? 1.45 : 1.0);
        $contacts = (int) round(66 * self::WEEK[$weekday - 1] * (0.82 + 0.34 * $day / self::DAYS) * $rush * $this->between(90, 110) / 100);
        for ($n = 0; $n < $contacts; $n++) {
            $hour = $this->pick(self::HOURS);
            $this->contact($midnight + $hour * 3600 + $this->between(0, 3599), $rush);
        }
        $this->reading($midnight, $contacts);
        $this->texts($midnight, $day);
        $this->site($midnight, $contacts);
        $this->house($midnight, $day, $weekday);
    }

    // ── a customer writes ──

    private function contact(int $at, float $rush): void
    {
        if ($at > $this->now) {
            return;
        }
        $door = $this->doors[$this->pick(array_column($this->doors, 'weight'))];
        $guest = $this->guest($door, $at);
        $topic = array_keys(self::TOPICS)[$this->pick(array_values(self::TOPICS))];
        $kind = $topic === 'deposits' && $this->chance(30) ? 'photo' : ($this->chance(6) ? 'voice' : ($this->chance(2) ? 'document' : 'text'));
        $this->world->message($this->local($at), $guest['chat'], 'customer', kind: $kind, more: ['language' => $guest['language']]);
        $this->world->decision($this->local($at + 1), $guest['chat'], 'supervisor', 'classify_message', null, ['intent' => $topic, 'provider' => 'addis', 'tokens_in' => $this->between(260, 480), 'tokens_out' => 24, 'latency_ms' => $this->between(300, 900)]);

        if ($topic === 'rg_risk' || $door['connection'] !== null || $this->chance(18)) { // a person answers a business account, and these cases always
            $guest['free'] = $this->ticket($at + 2, $guest, $topic, $topic === 'rg_risk' ? 'automation' : 'agent', $door, $rush);
        } else {
            $guest['free'] = $this->assistant($at + 3, $guest, $topic, $door, $rush);
        }
        $this->known[$door['ref'].$door['connection']][] = $guest;
    }

    /**
     * Someone who wrote before and is done with that, or someone new.
     *
     * @param  array{channel: string, ref: string, connection: ?string, weight: int}  $door
     * @return array{customer: string, chat: string, language: string, free: int}
     */
    private function guest(array $door, int $at): array
    {
        $key = $door['ref'].$door['connection'];
        $known = $this->known[$key] ?? [];
        if ($known !== [] && $this->chance(42)) {
            for ($try = 0; $try < 4; $try++) {
                $n = $this->between(max(0, count($known) - 400), count($known) - 1);
                if ($known[$n]['free'] < $at) {
                    array_splice($this->known[$key], $n, 1);

                    return $known[$n];
                }
            }
        }
        $language = $this->chance(66) ? 'am' : 'en';
        $customer = $this->world->customer('Customer '.++$this->people, $language, $this->local($at - 1), $door['channel']);

        return ['customer' => $customer, 'chat' => $this->world->chat($customer, $door['channel'], $door['ref'], $door['connection']), 'language' => $language, 'free' => 0];
    }

    /**
     * The assistant answers in one to three turns: it solves the matter, hands it over, or the customer goes quiet.
     *
     * @param  array{customer: string, chat: string, language: string, free: int}  $guest
     * @param  array{channel: string, ref: string, connection: ?string, weight: int}  $door
     */
    private function assistant(int $at, array $guest, string $topic, array $door, float $rush): int
    {
        $w = $this->world;
        $solves = ['deposits' => 46, 'withdrawals' => 38, 'verification' => 34, 'bonuses' => 62, 'betting_rules' => 74, 'technical' => 58, 'complaint' => 8][$topic] ?? 40;
        $end = $this->chance($solves) ? 'resolve' : ($this->chance(76) ? 'handoff' : 'answer');
        $article = $this->articles[$topic] ?? null;
        $of = ['intent' => $topic, 'language' => $guest['language'], 'endpoint_ref' => $door['ref']];
        for ($turn = $this->between(0, 2); $turn > 0; $turn--) {
            $at += $this->between(2, 5);
            if ($at > $this->now) {
                return $at;
            }
            $w->decision($this->local($at), $guest['chat'], 'chatbot', 'chatbot_turn', 'answer', ['confidence' => null] + $of + $this->turn(50));
            $w->message($this->local($at), $guest['chat'], 'ai');
            $at += $this->between(20, 240);
            if ($at > $this->now) {
                return $at;
            }
            $w->message($this->local($at), $guest['chat'], 'customer');
        }
        $at += $this->between(2, 5);
        if ($at > $this->now) {
            return $at;
        }
        if ($end === 'handoff') {
            $reason = ['low_confidence', 'customer_request', 'no_grounding', 'form_route', 'blocked_intent', 'message_limit', 'unsupported_language'][$this->pick([34, 27, 15, 11, 7, 4, 2])];

            return $this->ticket($at, $guest, $topic, 'ai_handoff', $door, $rush, ['response_payload' => ['handoff_reason' => $reason]] + $of + $this->turn($this->sure(8, 63)));
        }
        if ($end === 'answer') {
            $w->decision($this->local($at), $guest['chat'], 'chatbot', 'chatbot_turn', 'answer', $of + $this->turn($this->sure(35, 75)));
            $w->message($this->local($at), $guest['chat'], 'ai');

            return $at + 2 * 86_400;
        }
        $returns = $this->chance(11);
        $w->decision($this->local($at), $guest['chat'], 'chatbot', 'chatbot_turn', 'resolve', ['outcome' => $returns ? 'resolved_then_reopened' : 'resolved'] + $of + $this->turn(($returns ? 82 : 97) - $this->sure(0, 45)));
        $w->message($this->local($at), $guest['chat'], 'ai');
        if ($article !== null && $this->chance(70)) {
            $w->event($this->local($at), 'kb.article.cited_by_ai', ['article_id' => $article, 'variant_id' => $this->variants[$article], 'version_id' => $this->variants[$article], 'conversation_id' => $guest['chat'], 'decision_id' => null]);
        }
        if ($this->chance(62)) {
            $w->rating($this->local($at + 5), $guest['customer'], null, $guest['chat'], 'ai', $this->chance(46) ? $this->score($returns ? 45 : 16) : null, $this->local(min($this->now, $at + $this->between(20, 900))));
        }

        if (! $returns) {
            return $at + 8 * 86_400;
        }
        $back = $at + $this->between(3600, 90_000); // "solved", but here they are again, and now a person looks at it
        if ($back > $this->now) {
            return $back;
        }
        $w->message($this->local($back), $guest['chat'], 'customer');

        return $this->ticket($back + 2, $guest, $topic, 'agent', $door, 1.0);
    }

    /** A confidence between two limits, nearer to the lower one. */
    private function sure(int $low, int $high): int
    {
        return $low + intdiv(($high - $low) * $this->between(0, 100) * $this->between(20, 100), 10_000);
    }

    /** @return array<string, mixed> what one turn of the assistant costs, and how sure it was (per cent) */
    private function turn(int $sure): array
    {
        return [
            'provider' => 'addis', 'confidence' => $sure / 100, 'tokens_in' => $this->between(1100, 3600), 'tokens_out' => $this->between(70, 420),
            'latency_ms' => $this->between(900, 3200) + ($this->chance(8) ? 4000 : 0),
        ];
    }

    /**
     * A ticket from its opening to where it stands now. Every step has its time; what lies ahead of now has not happened.
     *
     * @param  array{customer: string, chat: string, language: string, free: int}  $guest
     * @param  array{channel: string, ref: string, connection: ?string, weight: int}  $door
     * @param  array<string, mixed>|null  $handover  the decision that handed the chat over
     * @return int when the customer's next matter may begin
     */
    private function ticket(int $at, array $guest, string $topic, string $source, array $door, float $rush, ?array $handover = null): int
    {
        if ($at > $this->now) {
            return $at;
        }
        $w = $this->world;
        $l = $this->local(...);
        $desk = $this->desks[$topic];
        $agent = $desk['agents'][$this->between(0, count($desk['agents']) - 1)];
        $hour = (int) (new DateTimeImmutable('@'.$at))->setTimezone($this->zone)->format('G');
        $priority = $topic === 'rg_risk' ? 'urgent' : ['low', 'normal', 'high', 'urgent'][$this->pick([8, 66, 20, 6])];
        $vip = $this->chance(9);
        $subjects = self::SUBJECTS[$topic];
        $ticket = $w->ticket($l($at), $guest['chat'], [
            'department_id' => $desk['department'], 'subject' => '[FIXTURE] '.$subjects[$this->between(0, count($subjects) - 1)], 'priority' => $priority, 'source' => $source,
            'tags' => array_values(array_filter([$vip ? 'vip' : null, $topic === 'withdrawals' && $this->chance(30) ? 'payout' : null, $this->chance(7) ? 'agent-shop' : null])),
        ])->waits($l($at), $desk['queue']);
        if ($handover !== null) {
            $w->decision($l($at), $guest['chat'], 'chatbot', 'chatbot_turn', 'handoff', $handover + ['ticket_id' => $ticket->id]);
        }
        if ($this->chance(34)) {
            $ticket->tell($l($at + 1), 'automation.rule.executed', ['rule_id' => $this->rules[$this->pick([5, 3, 2, 1])], 'matched' => true]);
        }

        if ($this->chance(2)) { // rubbish: no number may know it
            if ($at + 300 <= $this->now) {
                $ticket->assigned($l($at + 200), $agent)->spam($l($at + 300));
            }
            $ticket->save();

            return $at + 90 * 86_400;
        }

        // The wait: minutes by day, longer at the evening peak, long at night, very long on the day of the match.
        $slow = ($hour < 6 ? 5.0 : ($hour >= 18 && $hour <= 21 ? 1.7 : 1.0)) * ($rush > 2 ? 3.2 : $rush) * ($priority === 'urgent' ? 0.4 : 1.0) * ($vip ? 0.55 : 1.0);
        $taken = $at + (int) max(8, $this->spread(130, 0.95) * $slow);
        $answered = $taken + (int) max(15, $this->spread(150, 0.7) * $this->pace[$agent]);
        if ($door['channel'] === 'webchat') {
            $band = $slow > 4 ? 'long' : ($slow > 2 ? 'medium' : ($this->chance(84) ? 'short' : 'medium'));
            $w->insert('report_wait_estimates', ['ticket_id' => $ticket->id, 'queue_id' => $desk['queue'], 'band' => $band, 'shown_at' => $w->at($l($at))]);
        }
        if ($taken - $at > 1800 && $at + 1800 <= $this->now) {
            $ticket->tell($l($at + 1800), 'routing.starvation_boosted', ['queue_id' => $desk['queue']]);
        }
        if ($this->chance(1)) {
            $w->event($l($at + 1), 'routing.no_skill_match', ['queue_id' => $desk['queue'], 'ticket_id' => null, 'required_language' => 'om']);
        }

        /** @var list<array{0: int, 1: \Closure(): mixed}> $steps */
        $steps = [[$taken, fn () => $ticket->assigned($l($taken), $agent)]];
        $steps[] = [$answered, function () use ($ticket, $l, $answered, $agent, $guest, $topic): void {
            $this->say($ticket, $l($answered), $agent, $guest['chat'], $topic);
            $ticket->status($l($answered + 1), 'open', 'staff', $agent);
        }];
        if ($this->chance(28)) {
            $macro = $this->macros[$this->pick([6, 5, 3, 2, 2])];
            $steps[] = [$answered + 1, fn () => $ticket->tell($l($answered + 1), 'macro.used', ['macro_id' => $macro, 'agent_id' => $agent])];
        }
        $clock = $answered + 2;

        if ($topic !== 'rg_risk' && $this->chance(6)) { // the wrong desk
            $other = $this->desks[$topic === 'verification' ? 'deposits' : 'verification'];
            $next = $other['agents'][$this->between(0, count($other['agents']) - 1)];
            $away = $clock + $this->between(60, 600);
            $steps[] = [$away, fn () => $ticket->transferred($l($away), $other['department'], $agent)->assigned($l($away), null, 'system')->waits($l($away), $other['queue'])];
            $clock = $away + (int) $this->spread(260, 0.8);
            $caught = $clock;
            $agent = $next;
            $steps[] = [$caught, fn () => $ticket->assigned($l($caught), $next)];
            $said = $clock += 90;
            $steps[] = [$said, fn () => $this->say($ticket, $l($said), $next, $guest['chat'], $topic)];
        }

        $rounds = $this->pick([30, 34, 22, 14]);
        $pauses = [];
        for ($n = 0; $n < $rounds; $n++) {
            $asks = $clock + $this->between(40, 900);
            $slowly = $n === 0 && $this->chance(22);
            if ($slowly) { // the customer has to look something up
                $holds = $clock + 1;
                $asks = $clock + $this->between(3600, 9 * 3600);
                $steps[] = [$holds, fn () => $ticket->status($l($holds), 'pending_customer', 'staff', $agent)];
                $steps[] = [$asks, fn () => $ticket->status($l($asks), 'open', 'customer')];
                $pauses[] = [$holds, $asks, 'pending_customer'];
            }
            $steps[] = [$asks, fn () => $w->message($l($asks), $guest['chat'], 'customer')];
            $clock = $asks + (int) max(20, $this->spread(170, 0.8) * $this->pace[$agent]);
            $then = $clock;
            $steps[] = [$then, fn () => $this->say($ticket, $l($then), $agent, $guest['chat'], $topic)];
        }
        if ($this->chance(4)) {
            $up = $clock + 30;
            $steps[] = [$up, fn () => $ticket->escalated($l($up), ['supervisor_review', 'department', 'named'][$this->pick([6, 3, 1])])];
            $clock = $up + $this->between(600, 5400);
        }
        if ($this->chance(1)) {
            $lost = $clock + 20;
            $steps[] = [$lost, fn () => $ticket->tell($l($lost), 'rescue.flagged', ['reason' => $this->chance(70) ? 'heartbeat_lost' : 'orphaned', 'user_id' => $agent])];
        }

        if ($this->chance(7)) { // another house has to answer first: a bank, a phone company
            $asked = $clock + 20;
            $clock = $asked + $this->between(2400, 7 * 3600);
            $told = $clock;
            $steps[] = [$asked, fn () => $ticket->status($l($asked), 'pending_internal', 'staff', $agent)];
            $steps[] = [$told, fn () => $ticket->status($l($told), 'open', 'staff', $agent)];
            $pauses[] = [$asked, $told, 'pending_internal'];
        }
        $lingers = $this->chance(5); // some matters take days
        $solved = $clock + (int) ($lingers ? $this->between(1, 11) * 86_400 + $this->between(0, 40_000) : max(60, $this->spread(1500, 0.95) * $this->pace[$agent]));
        $steps[] = [$solved, function () use ($ticket, $l, $solved, $agent, $guest, $w): void {
            $w->message($l($solved - 1), $guest['chat'], 'agent', $agent);
            $ticket->resolved($l($solved), $agent);
            if ($this->chance(74)) {
                $when = $solved + $this->between(60, 7200);
                $w->rating($l($solved + 1), $guest['customer'], $ticket->id, $guest['chat'], 'human', $when <= $this->now && $this->chance(54) ? $this->score((int) round(4 + $this->pace[$agent] * 9)) : null, $l($when));
            }
        }];
        $end = $solved;
        if ($this->chance(7)) {
            $back = $solved + $this->between(3600, 2 * 86_400);
            $end = $back + (int) $this->spread(2400, 0.7) + 60;
            $steps[] = [$back, function () use ($ticket, $l, $back, $guest, $w): void {
                $w->message($l($back - 1), $guest['chat'], 'customer');
                $ticket->reopened($l($back));
            }];
            $steps[] = [$end, function () use ($ticket, $l, $end, $agent, $guest, $topic): void {
                $this->say($ticket, $l($end - 30), $agent, $guest['chat'], $topic);
                $ticket->resolved($l($end), $agent);
            }];
        }
        $closes = $end + 3 * 86_400;
        $steps[] = [$closes, fn () => $ticket->closed($l($closes))];
        usort($steps, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($steps as [$when, $step]) {
            if ($when > $this->now) {
                break;
            }
            $step();
        }

        $policy = $this->policies[$vip ? 'vip' : 'standard'];
        $first = ['low' => 1800, 'normal' => 900, 'high' => 600, 'urgent' => 300][$priority];
        $this->promise($ticket, $policy, 'first_response', $at, $first, $answered, []);
        $this->promise($ticket, $policy, 'resolution', $at, $vip ? 14_400 : 28_800, $solved, $pauses);
        $ticket->save();

        if ($this->chance(2) && $at + 1200 <= $this->now) { // the same matter written twice
            $w->ticket($l($at + 600), $w->chat($guest['customer'], 'telegram', $this->doors[0]['ref']), ['department_id' => $desk['department'], 'subject' => '[FIXTURE] '.$subjects[0]])->mergedInto($l($at + 1200), $ticket, $agent)->save();
        }
        $this->follow($at, $solved, $ticket->id, $guest);

        return $closes + 60;
    }

    /** An agent's answer; often the assistant drafted it. */
    private function say(ReportTicket $ticket, string $local, string $agent, string $chat, string $topic): void
    {
        $fails = $this->chance(2);
        $ticket->reply($local, $agent, $fails ? 'queued' : 'delivered');
        if ($this->chance(31)) {
            $outcome = ['inserted_edited', 'inserted_unedited', 'discarded', null][$this->pick([5, 3, 2, 1])];
            $this->world->decision($local, $chat, 'copilot', 'draft_reply', $this->chance(9) ? 'low_confidence_locked' : 'answer', [
                'intent' => $topic, 'provider' => 'addis', 'outcome' => $outcome, 'outcome_meta' => $outcome === null || $outcome === 'discarded' ? null : ['message_id' => $ticket->said],
                'confidence' => null, 'tokens_in' => $this->between(900, 2600), 'tokens_out' => $this->between(60, 260), 'latency_ms' => $this->between(900, 2600),
            ]);
        }
        if ($this->chance(5)) {
            $this->world->message($local, $chat, 'system', state: 'failed_final', kind: 'text', more: ['delivery_error' => ['reason' => ['blocked_by_user', 'window_expired', 'network_error', 'rate_limited'][$this->pick([5, 4, 2, 1])]]]);
        }
    }

    /**
     * A promise kept or broken, with its warning at four fifths of the time.
     *
     * @param  array{id: string, name: string}  $policy
     * @param  list<array{0: int, 1: int, 2: string}>  $pauses
     */
    private function promise(ReportTicket $ticket, array $policy, string $stage, int $from, int $allowed, int $done, array $pauses): void
    {
        $l = $this->local(...);
        $held = array_sum(array_map(static fn (array $pause): int => $pause[1] - $pause[0], $pauses));
        $broken = $from + $allowed + $held;
        $warned = $broken - intdiv($allowed, 5);
        $late = $done > $broken;
        $ticket->sla($policy['id'], $policy['name'], $stage, $l($from), $allowed,
            met: ! $late && $done <= $this->now ? $l($done) : null,
            breached: $late && $broken <= $this->now ? $l($broken) : null,
            warned: $done > $warned && $warned <= $this->now ? $l($warned) : null,
            pauses: array_values(array_map(static fn (array $pause): array => [$l($pause[0]), $l($pause[1]), $pause[2]], array_filter($pauses, fn (array $pause): bool => $pause[1] <= $this->now))));
    }

    // ── beside the tickets ──

    /** @param array{customer: string, chat: string, language: string, free: int} $guest */
    private function follow(int $at, int $solved, string $ticket, array $guest): void
    {
        if (! $this->chance(34)) {
            return;
        }
        $of = ['ticket_id' => $ticket, 'conversation_id' => $guest['chat'], 'customer_id' => $guest['customer'], 'language' => $guest['language']];
        $this->text($at + 4, 'ticket_created', $of);
        if ($solved <= $this->now) {
            $this->text($solved + 4, 'ticket_resolved', $of);
        }
        if ($this->chance(16)) {
            $this->text($at + $this->between(20 * 3600, 23 * 3600), 'window_reengagement', $of);
        }
    }

    /** @param array<string, mixed> $of */
    private function text(int $at, string $event, array $of, ?string $campaign = null): void
    {
        if ($at > $this->now) {
            return;
        }
        $hour = (int) (new DateTimeImmutable('@'.$at))->setTimezone($this->zone)->format('G');
        $way = $this->gateways[$this->chance(68) ? 0 : 1];
        $day = intdiv($at - $this->first, 86_400);
        $trouble = $way === $this->gateways[1] && ($day === self::DAYS - 17 || $day === self::DAYS - 16);
        $abroad = $this->chance(3);
        $segments = $this->chance(24) ? 2 : 1;
        $row = $of + [
            'event' => $event, 'gateway_id' => $way['id'], 'template_id' => $this->templates[$event], 'broadcast_id' => $campaign, 'language' => 'am',
            'phone' => ($abroad ? '+2540000' : '+25190000').sprintf('%04d', $this->between(0, 9999)), 'segments' => $segments,
            'lane' => $campaign !== null ? 'sms-broadcast' : ($event === 'window_reengagement' ? 'sms-reengagement' : 'sms-transactional'),
        ];
        if ($this->chance($hour < 7 || $hour > 21 ? 24 : 5)) {
            $this->world->sms($this->local($at), 'skipped', ['gateway_id' => null, 'segments' => null, 'skip_reason' => $hour < 7 || $hour > 21 ? 'quiet_hours' : ['opted_out', 'duplicate', 'no_phone', 'rg_flagged', 'marketing_suppressed'][$this->pick([5, 4, 3, 1, 2])]] + $row);

            return;
        }
        if ($this->chance($abroad ? 30 : 1)) {
            $this->world->sms($this->local($at), 'failed', ['segments' => null, 'fail_reason' => $abroad ? 'no_route' : 'network_error'] + $row);

            return;
        }
        $state = $trouble ? ['delivered', 'undelivered', 'expired'][$this->pick([35, 25, 40])] : ['delivered', 'undelivered', 'expired', 'sent'][$this->pick([930, 40, 28, 2])];
        $takes = (int) max(2, $this->spread($trouble ? 240 : 9, 0.8));
        if ($state === 'delivered' && $at + $takes > $this->now) {
            $state = 'sent';
        }
        $this->world->sms($this->local($at), $state, $row + [
            'sent_at' => $this->world->at($this->local($at)), 'delivered_at' => $state === 'delivered' ? $this->world->at($this->local($at + $takes)) : null,
            'cost_amount' => round($way['price'] * $segments, 4), 'cost_currency' => 'ETB',
            'raw_dlrs' => $state === 'delivered' || $state === 'undelivered' ? [['status' => $state], ...($this->chance(1) ? [['status' => 'contradiction_undelivered']] : [])] : [],
        ]);
    }

    /** People read articles on the website and in the chat, and some say whether it helped. */
    private function reading(int $midnight, int $contacts): void
    {
        $topics = array_keys($this->articles);
        for ($n = (int) round($contacts * 1.3); $n > 0; $n--) {
            $at = $midnight + $this->pick(self::HOURS) * 3600 + $this->between(0, 3599);
            $topic = $topics[$this->pick([30, 24, 12, 12, 10, 8])];
            if ($at > $this->now) {
                continue;
            }
            $article = $this->articles[$topic];
            $door = $this->doors[$this->pick(array_column($this->doors, 'weight'))];
            $chats = $this->known[$door['ref'].$door['connection']] ?? [];
            $chat = $chats !== [] && $this->chance(35) ? $chats[$this->between(max(0, count($chats) - 60), count($chats) - 1)]['chat'] : null;
            $this->world->event($this->local($at), 'kb.article.viewed', ['article_id' => $article, 'variant_id' => $this->variants[$article], 'version_id' => $this->variants[$article], 'language' => 'am', 'surface' => $door['channel'] === 'webchat' ? 'widget' : 'telegram', 'conversation_id' => $chat]);
            if ($this->chance(14)) {
                $score = $this->chance($topic === 'withdrawals' ? 48 : 81) ? 1 : -1;
                $source = $door['channel'] === 'webchat' ? 'widget' : 'telegram';
                $vote = $this->world->insert('kb_feedback', ['article_id' => $article, 'variant_id' => $this->variants[$article], 'source' => $source, 'visitor_hash' => Str::random(16), 'score' => $score, 'created_at' => $this->world->at($this->local($at)), 'updated_at' => $this->world->at($this->local($at))]);
                $this->world->event($this->local($at), 'kb.feedback.received', ['article_id' => $article, 'variant_id' => $this->variants[$article], 'feedback_id' => $vote, 'source' => $source, 'score' => $score]);
            }
        }
    }

    /** The campaigns, and what the gateways say of themselves. */
    private function texts(int $midnight, int $day): void
    {
        $campaigns = [self::DAYS - 71 => 'Welcome back, October', self::DAYS - 40 => 'New payout times', self::DAYS - 12 => 'Holiday opening hours'];
        if (isset($campaigns[$day])) {
            $at = $midnight + 11 * 3600;
            $template = $this->templates['service_announcement'];
            $version = $this->world->insert('sms_template_versions', ['template_id' => $template, 'version' => $day + 1, 'body' => '[FIXTURE] '.$campaigns[$day], 'encoding' => 'ucs2', 'segments_estimate' => 1, 'published_by' => $this->author]);
            $campaign = $this->world->insert('sms_broadcasts', ['name' => $campaigns[$day], 'template_id' => $template, 'template_version_id' => $version, 'state' => 'done', 'launched_by' => $this->author, 'launched_at' => $this->world->at($this->local($at)), 'monthly_bucket' => substr($this->local($at), 0, 7), 'created_at' => $this->world->at($this->local($at))]);
            for ($n = 0; $n < 420; $n++) {
                $this->text($at + $n * 4, 'service_announcement', [], $campaign);
            }
        }
        foreach ([self::DAYS - 17 => 'down', self::DAYS - 15 => 'healthy', 30 => 'degraded', 31 => 'healthy'] as $when => $health) {
            if ($when === $day) {
                $this->world->event($this->local($midnight + 9 * 3600), 'sms.gateway.health_changed', ['gateway_id' => $this->gateways[1]['id'], 'old_health' => $health === 'healthy' ? 'down' : 'healthy', 'new_health' => $health]);
            }
        }
        if ($this->chance(45) && $midnight + 54_000 < $this->now) {
            $this->world->event($this->local($midnight + 54_000), 'sms.optout.added', ['phone_hash' => null, 'source' => $this->chance(70) ? 'inbound_stop' : 'staff', 'customer_id' => null]);
        }
    }

    /** The counters of the two websites: they stand for whole days. */
    private function site(int $midnight, int $contacts): void
    {
        foreach (array_filter($this->doors, static fn (array $door): bool => $door['channel'] === 'webchat') as $n => $door) {
            $loads = (int) round($contacts * $door['weight'] * $this->between(85, 115) / 190 * min(1.0, ($this->now - $midnight) / 86_400));
            $shown = intdiv($loads, 6);
            $this->world->insert('widget_health_counters', ['widget_id' => $door['ref'], 'day' => substr($this->local($midnight + 60), 0, 10), 'loads' => $loads, 'opens' => (int) round($loads * $this->between(14, 21) / 100),
                'errors' => $this->between(0, max(1, intdiv($loads, 140))), 'mount_fail_csp' => $this->chance(12) ? $this->between(1, 6) : 0, 'proactive_shown' => $shown, 'proactive_accepted' => (int) round($shown * $this->between(8, 19) / 100)]);
        }
    }

    /** Sign-ins, rights, keys, lines: the rest of the house. */
    private function house(int $midnight, int $day, int $weekday): void
    {
        $w = $this->world;
        $tell = function (int $at, string $name, array $payload) use ($w): void {
            if ($at <= $this->now) {
                /** @var array<string, mixed> $payload */
                $w->event($this->local($at), $name, $payload);
            }
        };
        foreach (array_merge(...array_values($this->agents)) as $n => $agent) {
            if ($this->chance($weekday > 5 ? 55 : 86)) {
                $tell($midnight + ($n % 3) * 28_800 + 25_200 + $this->between(0, 1500), 'auth.login.succeeded', ['user_id' => $agent]);
            }
        }
        for ($n = $day === self::DAYS - 33 ? 46 : $this->between(0, 4); $n > 0; $n--) { // one night somebody tried many passwords
            $tell($midnight + ($day === self::DAYS - 33 ? 7200 + $n * 20 : $this->between(25_200, 80_000)), 'auth.login.failed', ['reason' => ['bad_credentials', '2fa_failed', 'locked', 'disabled_user', 'ip_blocked'][$this->pick([12, 3, 2, 1, 1])]]);
        }
        for ($n = $this->between(1, 5); $n > 0; $n--) {
            $tell($midnight + $this->between(30_000, 80_000), 'telegram.window.expired', ['conversation_id' => null, 'expires_at' => null]);
        }
        $bots = array_values(array_filter($this->doors, static fn (array $door): bool => $door['channel'] === 'telegram'));
        for ($n = $this->between(0, 3); $n > 0; $n--) {
            $tell($midnight + $this->between(30_000, 80_000), 'telegram.bot_blocked', ['bot_id' => $bots[$this->between(0, 1)]['ref'], 'customer_id' => null]);
        }
        $rare = ['rbac.highrisk.granted' => [6, ['permission' => ['tickets.export', 'customers.export', 'reports.export'][$day % 3]]], 'automation.loop_guard.tripped' => [5, ['guard' => 'per_ticket', 'rule_id' => $this->rules[1], 'ticket_id' => null]],
            'transcript.exported' => [22, ['format' => $day % 2 === 0 ? 'pdf' : 'txt', 'conversation_id' => null]], 'retention.completed' => [100, []], 'customer.merged' => [14, ['source_customer_id' => null, 'target_customer_id' => null]],
            'telegram.window.calibrated' => [10, ['conversation_id' => null, 'connection_id' => $day % 2 === 0 ? 'demo-payments' : 'demo-service']], 'ai.anomaly.detected' => [6, ['decision_id' => null, 'kind' => 'volume', 'intent' => 'deposits']],
            'kb.feedback.anomaly' => [4, ['article_id' => $this->articles['withdrawals']]]];
        foreach ($rare as $name => [$often, $payload]) {
            if ($this->chance($often)) {
                $tell($midnight + $this->between(10_000, 80_000), $name, $payload);
            }
        }
        if ($day === self::DAYS - 25 || $day === 40) { // the match overloads a bot, and an account is paused for a morning
            $tell($midnight + 72_000, 'channel.health.changed', ['channel' => 'telegram', 'channel_ref_id' => $this->doors[0]['ref'], 'status' => 'degraded', 'previous' => 'healthy']);
            $tell($midnight + 74_400, 'channel.health.changed', ['channel' => 'telegram', 'channel_ref_id' => $this->doors[0]['ref'], 'status' => 'down', 'previous' => 'degraded']);
            $tell($midnight + 81_000, 'channel.health.changed', ['channel' => 'telegram', 'channel_ref_id' => $this->doors[0]['ref'], 'status' => 'healthy', 'previous' => 'down']);
            $tell($midnight + 73_000, 'ai.provider.health_changed', ['provider' => 'addis', 'status' => 'degraded']);
            $tell($midnight + 82_000, 'ai.provider.health_changed', ['provider' => 'addis', 'status' => 'healthy']);
        }
        if ($day === self::DAYS - 6) {
            $tell($midnight + 30_000, 'telegram.connection.paused', ['connection_id' => 'demo-service', 'reason' => 'rights']);
            $tell($midnight + 47_000, 'telegram.connection.active', ['connection_id' => 'demo-service']);
        }
        for ($n = $this->between(18, 46); $n > 0; $n--) {
            $at = $midnight + $this->pick(self::HOURS) * 3600 + $this->between(0, 3599);
            if ($at <= $this->now) {
                $w->insert('audit_log', ['action_key' => 'fixture.demo', 'entity' => 'fixture', 'actor_type' => 'system', 'payload' => ['n' => $n], 'occurred_at' => $w->at($this->local($at))]);
            }
        }
    }

    // ── the company itself ──

    private function company(): void
    {
        $w = $this->world;
        $born = $w->at($this->local($this->first - 20 * 86_400));
        $w->insert('business_calendars', ['name' => 'Every day, 07:00 to 23:00', 'timezone' => $w->zone, 'is_tenant_default' => true, 'created_at' => $born,
            'weekdays' => array_fill_keys(['1', '2', '3', '4', '5', '6', '7'], [['open' => '07:00', 'close' => '23:00']])]);
        $plan = [
            'payments' => ['Payments', 'ክፍያዎች', ['deposits' => 'Deposits', 'withdrawals' => 'Withdrawals'], 'Payments crew'],
            'verification' => ['Verification', 'ማረጋገጫ', ['verification' => 'Account checks'], 'Verification crew'],
            'bets' => ['Bets and bonuses', 'ውርርድና ቦነስ', ['bonuses' => 'Bonuses', 'betting_rules' => 'Betting rules'], 'Betting crew'],
            'technical' => ['Technical help', 'የቴክኒክ እርዳታ', ['technical' => 'App and website'], 'Technical crew'],
        ];
        foreach ($plan as $key => [$name, $amharic, $queues, $crew]) {
            $people = $this->agents[$key];
            $team = $w->team($crew);
            foreach ($people as $n => $person) {
                $w->membership($team, $person, $this->local($this->first - 10 * 86_400));
                $w->insert('team_members', ['team_id' => $team, 'user_id' => $person]);
                $this->pace[$person] = [0.72, 1.0, 1.3, 0.88, 1.12, 1.55][$n % 6];
            }
            $department = $this->department($name, $amharic, $queues, $people);
            foreach ($people as $person) {
                $w->insert('user_departments', ['user_id' => $person, 'department_id' => $department, 'kind' => 'direct', 'created_at' => $born]);
            }
        }
        $careful = array_slice($this->agents['verification'], 0, 2);
        $this->department('Safer gambling', 'ኃላፊነት ያለው ውርርድ', ['rg_risk' => 'Safer gambling'], $careful, true);
        $this->desks['complaint'] = $this->desks['deposits'];

        foreach (['standard' => ['Standard service', []], 'vip' => ['VIP service', ['tag' => 'vip']]] as $key => [$name, $match]) {
            $this->policies[$key] = ['id' => $w->insert('sla_policies', ['name' => $name, 'position' => count($this->policies) + 1, 'clock_mode' => 'calendar', 'targets' => [], 'match_conditions' => $match]), 'name' => $name];
        }
        foreach (['Ask for the receipt', 'Payout takes one working day', 'Please send your ID', 'Bonus rules', 'Restart the app'] as $name) {
            $this->macros[] = $w->insert('macros', ['scope' => 'tenant', 'name' => $name, 'body' => '[FIXTURE] '.$name]);
        }
        foreach (['Tag large payouts' => 'ticket.created', 'VIP goes first' => 'ticket.created', 'Say sorry after a missed target' => 'sla.breached', 'Low rating to a lead' => 'csat.received'] as $name => $trigger) {
            $this->rules[] = $w->insert('automation_rules', ['name' => $name, 'trigger' => $trigger, 'position' => count($this->rules) + 1]);
        }
        foreach ([['Website checks', 100, 3], ['Old data export', 140, 118], ['Reports for the board', 60, null]] as [$name, $made, $used]) {
            $w->insert('personal_access_tokens', ['tokenable_type' => 'user', 'tokenable_id' => $this->author, 'name' => $name, 'token' => hash('sha256', Str::random(20)), 'created_at' => $w->at($this->local($this->now - $made * 86_400)), 'last_used_at' => $used === null ? null : $w->at($this->local($this->now - $used * 86_400))]);
        }
    }

    /**
     * @param  array<string, string>  $queues  topic → name; the first one is the department's own
     * @param  list<string>  $people
     */
    private function department(string $name, string $amharic, array $queues, array $people, bool $careful = false): string
    {
        [$department, $first] = $this->world->department($name, 5, $careful);
        $db = \Illuminate\Support\Facades\DB::connection('pgsql_platform');
        $db->table('departments')->where('id', $department)->update(['name' => json_encode(['en' => $name, 'am' => $amharic], JSON_THROW_ON_ERROR)]);
        foreach (array_keys($queues) as $n => $topic) {
            $queue = $n === 0 ? $first : $this->world->insert('queues', ['department_id' => $department, 'name' => $queues[$topic], 'capacity_per_agent' => 5]);
            if ($n === 0) {
                $db->table('queues')->where('id', $queue)->update(['name' => $queues[$topic]]);
            }
            foreach ($people as $person) {
                $this->world->insert('queue_members', ['queue_id' => $queue, 'user_id' => $person, 'kind' => 'direct']);
            }
            $this->desks[$topic] = ['department' => $department, 'queue' => $queue, 'agents' => $people];
        }

        return $department;
    }

    private function lines(): void
    {
        $w = $this->world;
        $born = $w->at($this->local($this->first - 20 * 86_400));
        $bots = [];
        foreach ([['Demo Support', 'demo_support', 44], ['Demo Payouts', 'demo_payouts', 12]] as [$name, $handle, $weight]) {
            $bots[] = $bot = $w->insert('telegram_bots', ['telegram_bot_id' => $this->between(1_000_000, 9_999_999), 'username' => 'fixture_'.$handle.'_bot', 'display_name' => $name, 'created_at' => $born]);
            $this->doors[] = ['channel' => 'telegram', 'ref' => $bot, 'connection' => null, 'weight' => $weight];
        }
        foreach ([['demo-payments', 'Demo Payments desk', 13], ['demo-service', 'Demo Service desk', 7]] as [$connection, $name, $weight]) {
            $w->insert('telegram_business_connections', ['bot_id' => $bots[0], 'connection_id' => $connection, 'account_user_id' => $this->between(1_000_000, 9_999_999), 'account_name' => $name, 'account_username' => 'fixture_'.str_replace('-', '_', $connection), 'user_chat_id' => $this->between(1_000_000, 9_999_999), 'state' => 'active', 'can_reply' => true, 'created_at' => $born]);
            $w->event($this->local($this->first - 20 * 86_400), 'telegram.connection.active', ['connection_id' => $connection]);
            $this->doors[] = ['channel' => 'telegram', 'ref' => $bots[0], 'connection' => $connection, 'weight' => $weight];
        }
        foreach ([['Demo website', 18], ['Demo agent portal', 6]] as [$name, $weight]) {
            $key = $w->insert('tenant_keys', ['kind' => 'widget', 'prefix' => 'fx_'.Str::random(8), 'hash' => hash('sha256', Str::random(20)), 'label' => $name]);
            $this->doors[] = ['channel' => 'webchat', 'ref' => $w->insert('widgets', ['key_id' => $key, 'name' => $name, 'created_at' => $born]), 'connection' => null, 'weight' => $weight];
        }
    }

    private function library(): void
    {
        $w = $this->world;
        $category = $w->insert('kb_categories', ['depth' => 1, 'name' => ['en' => 'Help', 'am' => 'እርዳታ'], 'slug' => 'demo-help']);
        $titles = [
            'deposits' => ['Why is my deposit not there yet?', 'ተቀማጬ ለምን አልገባም?'], 'withdrawals' => ['How long does a withdrawal take?', 'ገንዘብ ማውጣት ምን ያህል ጊዜ ይወስዳል?'],
            'verification' => ['How to verify your account', 'መለያዎን እንዴት ያረጋግጣሉ'], 'bonuses' => ['How the welcome bonus works', 'የመነሻ ቦነስ እንዴት ይሠራል'],
            'betting_rules' => ['When a match is called off', 'ጨዋታ ሲሰረዝ ምን ይሆናል'], 'technical' => ['Install the app', 'መተግበሪያውን ይጫኑ'],
        ];
        foreach ($titles as $topic => [$english, $amharic]) {
            $article = $this->articles[$topic] = $w->insert('kb_articles', ['category_id' => $category, 'source_language' => 'en', 'created_by' => $this->author]);
            $this->variants[$article] = $w->insert('kb_article_variants', ['article_id' => $article, 'language' => 'en', 'title' => $english, 'slug' => 'demo-'.str_replace('_', '-', $topic), 'status' => 'published']);
            $w->insert('kb_article_variants', ['article_id' => $article, 'language' => 'am', 'title' => $amharic, 'slug' => 'demo-am-'.str_replace('_', '-', $topic), 'status' => 'published']);
        }
    }

    private function phones(): void
    {
        foreach ([['Demo Gateway One', 0.42], ['Demo Gateway Two', 0.31]] as [$name, $price]) {
            $this->gateways[] = ['id' => $this->world->insert('sms_gateways', ['name' => $name, 'driver' => 'http_generic']), 'price' => $price];
        }
        foreach (['ticket_created' => 'We have your request', 'ticket_resolved' => 'Your request is solved', 'window_reengagement' => 'Write to us again on Telegram', 'service_announcement' => 'Announcement'] as $event => $name) {
            $this->templates[$event] = $this->world->insert('sms_templates', ['event' => $event, 'language' => 'am', 'name' => $name]);
        }
    }

    // ── dice ──

    private function local(int $at): string
    {
        return (new DateTimeImmutable('@'.$at))->setTimezone($this->zone)->format('Y-m-d H:i:s');
    }

    private function between(int $low, int $high): int
    {
        return $this->dice->getInt($low, max($low, $high));
    }

    private function chance(int $percent): bool
    {
        return $this->between(1, 100) <= $percent;
    }

    /** @param list<int> $weights */
    private function pick(array $weights): int
    {
        $roll = $this->between(1, max(1, array_sum($weights)));
        foreach ($weights as $n => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return $n;
            }
        }

        return 0;
    }

    /** Seconds around a median with a long tail to the slow side, as waits have it. */
    private function spread(int $median, float $wide): float
    {
        $u = max(1, $this->between(1, 9999)) / 10_000;
        $v = $this->between(0, 9999) / 10_000;

        return $median * exp($wide * sqrt(-2 * log($u)) * cos(2 * M_PI * $v));
    }

    /** Stars as customers give them: mostly five, some four, and the unhappy ones rather one than two. */
    private function score(int $unhappy): int
    {
        return $this->chance($unhappy) ? [1, 2, 3][$this->pick([5, 2, 4])] : [5, 4][$this->pick([72, 28])];
    }
}
