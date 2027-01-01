<?php

declare(strict_types=1);

use App\Domain\Reports\Sources\EventTime;
use App\Domain\Reports\Sources\FactSources;
use App\Domain\Reports\Sources\LineDayFacts;
use App\Domain\Reports\Sources\MessageFacts;
use App\Domain\Reports\Sources\SmsFactSource;
use App\Domain\Reports\Sources\TicketTimeline;
use App\Domain\Reports\Store\Fact;
use App\Domain\Reports\Store\Rhythm;
use App\Domain\Reports\Store\Sampler;
use App\Domain\Reports\Store\Touches;
use App\Domain\Sla\Instances\StageLifecycle;
use App\Domain\Sms\Pipeline\SmsLifecycle;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Jobs\Reports\ReportTouchConsumer;
use App\Models\SmsMessage;
use App\Models\Ticket;
use App\Support\Events\EventPublisher;
use App\Support\Events\OutboxRelay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 T-02, NFR-06, FR-02 — what reaches the reports first, last, or not at all
|--------------------------------------------------------------------------
|
| One event goes to several workers at once, and some of them change what the reports count. Whoever is first, the numbers end
| the same, and the nightly check raises no alarm over a word that is still on its way.
|
*/

/** Everything that happened is heard, and the hourly look is done: nothing more will come by itself. */
function everythingHeard(GoldenScene $scene): void
{
    commitFixtures();
    $known = DB::table('events')->pluck('id')->all();
    Queue::fake();
    asPlatformWorker(static fn (): int => app(OutboxRelay::class)->relayBatch(1000));
    bindTenant($scene->tenant);
    foreach (DB::table('events')->whereNotIn('id', $known)->orderBy('id')->pluck('id') as $id) {
        app()->call([new ReportTouchConsumer($id), 'handle']);
    }
    app(Rhythm::class)->look();
    $scene->count();
}

it('counts a kept service target also when the SLA worker stops the clock a moment after the reports have counted', function (bool $late): void {
    GoldenScene::run(function (GoldenScene $scene) use ($late): void {
        $w = $scene->week->world;
        $policy = DB::connection('pgsql_platform')->table('sla_policies')->where('tenant_id', $scene->tenant->identifier())->value('id');
        [$department, $queue] = $w->department('Race');
        $ticket = $w->ticket($w->day(0, '09:00:00'), $w->chat($w->customer('Race')), ['department_id' => $department])->waits($w->day(0, '09:00:01'), $queue)->assigned($w->day(0, '09:01:00'), $scene->boss->identifier())
            ->resolved($w->day(0, '09:30:00'), $scene->boss->identifier())
            ->sla((string) $policy, 'Race', 'resolution', $w->day(0, '09:00:00'), 7200)->save();
        DB::connection('pgsql_platform')->table('sla_instances')->where('ticket_id', $ticket->id)->update(['policy_snapshot' => json_encode(['name' => 'Race', 'pause_conditions' => (object) [], 'targets' => (object) []])]);
        $stopTheClock = static fn () => app(StageLifecycle::class)->onStatusChanged($ticket->id, 'open', 'resolved', $w->at($w->day(0, '09:30:00')));

        // ticket.status_changed goes to two workers of two queue families at the same time: SlaLifecycleConsumer and ReportTouchConsumer
        bindTenant($scene->tenant);
        $event = (string) DB::table('events')->where('name', 'ticket.resolved')->where('payload->ticket_id', $ticket->id)->value('id');
        if (! $late) {
            $stopTheClock();
        }
        app()->call([new ReportTouchConsumer($event), 'handle']);
        $scene->count();
        if ($late) {
            $stopTheClock();
        }
        everythingHeard($scene);

        expect(app(Touches::class)->waiting())->toBe(0);
        $met = DB::table('report_facts')->where('ticket_id', $ticket->id)->where('fact', 'sla.met')->count();
        app(Sampler::class)->check(1000, 10);
        $wrong = json_decode((string) DB::table('report_checks')->orderByDesc('id')->value('details'), true);
        $mine = array_values(array_filter($wrong, static fn (array $one): bool => $one['id'] === $ticket->id));
        expect([$met, $mine])->toBe([1, []]);
    });
})->with(['the SLA worker is first' => false, 'the reports are first' => true]);

it('still knows that a line works whose last change is older than the kept history', function (bool $kept): void {
    GoldenScene::run(function (GoldenScene $scene) use ($kept): void {
        $w = $scene->week->world;
        $bot = $w->insert('telegram_bots', oldBot());
        $w->insert('telegram_business_connections', ['bot_id' => $bot, 'connection_id' => 'old-line', 'account_user_id' => 7, 'user_chat_id' => 7, 'account_name' => 'Old line', 'state' => 'active', 'created_at' => $w->at($w->day(0, '08:00', 8))]);
        if ($kept) {
            $w->event($w->day(0, '08:00', 8), 'telegram.connection.active', ['connection_id' => 'old-line']);
        }
        bindTenant($scene->tenant);
        $facts = app(FactSources::class)->get(LineDayFacts::TYPE)->facts('account:old-line@'.$w->day(2, ''));
        expect(array_sum(array_map(static fn ($fact): float => $fact->fact === 'line.known' ? $fact->value : 0.0, $facts)))->toBe(86400.0);
    }, counted: false, lived: false);
})->with(['its last change is in the history' => true, 'its last change was 13 months ago and is gone from the history' => false]);

/** @return array<string, mixed> */
function oldBot(): array
{
    return ['telegram_bot_id' => 4242, 'username' => 'fixture_old_bot', 'display_name' => 'Old bot'];
}

it('counts a receipt that contradicts an earlier one, though the message keeps its state (Doc 14 EC-04)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $gateway = (string) DB::table('sms_messages')->whereNotNull('gateway_id')->value('gateway_id');
        $sms = $scene->week->world->sms($scene->week->world->day(1, '10:00:00'), 'delivered', ['gateway_id' => $gateway, 'provider_id' => 'fixture-late-receipt']);
        bindTenant($scene->tenant);
        $contradictions = static fn (): int => DB::table('report_facts')->where('source_id', $sms)->where('fact', 'sms.contradiction')->count();
        app(Touches::class)->add([[SmsFactSource::TYPE, $sms]]);
        $scene->count();
        expect($contradictions())->toBe(0);

        $row = SmsMessage::query()->findOrFail($sms);
        DB::transaction(function () use ($row): void { // as DlrApplier writes it: the state stands, the receipt is kept
            $row->raw_dlrs = [['at' => gmdate(DATE_ATOM), 'raw' => 'UNDELIV', 'code' => null, 'status' => 'undelivered', 'annotation' => 'contradiction_undelivered_after_delivered']];
            $row->save();
            app(SmsLifecycle::class)->publish('sms.receipt.noted', $row, 'contradiction_undelivered_after_delivered');
        });
        everythingHeard($scene);

        expect($contradictions())->toBe(1);
    });
});

it('raises no alarm over a change whose event has not been heard yet, and counts it when it is (NFR-06)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        app(Sampler::class)->check(1000, 10);
        $ticket = $scene->week->tickets['one'];
        $was = DB::table('tickets')->where('id', $ticket->id)->value('priority');
        DB::transaction(function () use ($ticket, $scene, $was): void {
            DB::table('tickets')->where('id', $ticket->id)->update(['priority' => 'urgent']);
            app(EventPublisher::class)->publish('ticket.priority_changed', ['tenant_id' => $scene->tenant->identifier(), 'ticket_id' => $ticket->id, 'conversation_id' => $scene->week->chats['one'], 'old_priority' => $was, 'new_priority' => 'urgent', 'actor_type' => 'system', 'actor_id' => null]);
        });
        $told = app(Sampler::class)->check(1000, 10);

        expect($told['drifted'])->toBe(0)
            ->and(DB::table('report_touches')->where('source_id', $ticket->id)->exists())->toBeTrue(); // it is looked at again
    });
});

it('counts no waiting from what the bot answered by itself, and counts it where the customer asks for a person (FR-02, Doc 12 FR-09)', function (?bool $forStaff, float $waited): void {
    GoldenScene::run(function (GoldenScene $scene) use ($forStaff, $waited): void {
        $w = $scene->week->world;
        $chat = $w->chat($w->customer('Presses start'));
        if ($forStaff !== null) {
            $start = $w->message($w->day(0, '09:00:00'), $chat, 'customer', more: ['body' => '/start']);
            DB::connection('pgsql_platform')->table('messages')->where('id', $start)->update(['channel_meta' => json_encode(['self_service' => ['act' => 'start', 'for_staff' => $forStaff, 'done' => true]])]);
            $w->message($w->day(0, '09:00:01'), $chat, 'system', state: 'sent');
        }
        $w->message($w->day(0, '14:00:00'), $chat, 'customer');
        $reply = $w->message($w->day(0, '14:02:00'), $chat, 'agent', $scene->boss->identifier(), 'sent');
        bindTenant($scene->tenant);
        $facts = iterator_to_array(app(FactSources::class)->get(MessageFacts::TYPE)->facts($reply));

        expect(array_values(array_map(static fn (Fact $fact): float => $fact->value, array_filter($facts, static fn (Fact $fact): bool => $fact->fact === 'message.response'))))->toBe([$waited]);
    }, counted: false, lived: false);
})->with(['an ordinary question' => [null, 120.0], 'START in the morning' => [false, 120.0], 'the button for a person in the morning' => [true, 18_120.0]]);

it('leaves the past of a ticket where it was when a place in a queue takes it to another department (EC-04)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $w = $scene->week->world;
        [$a, $queueA] = $w->department('Deposits A');
        [$b, $queueB] = $w->department('Payments B');
        $ticket = $w->ticket($w->day(0, '09:00:00'), $w->chat($w->customer('Moved')), ['department_id' => $a])->waits($w->day(0, '09:00:01'), $queueA)->save();
        $w->event($w->day(2, '11:00:00'), 'ticket.waiting', ['ticket_id' => $ticket->id, 'conversation_id' => null, 'queue' => $queueB, 'position' => null, 'old_department_id' => $a, 'new_department_id' => $b]);
        DB::connection('pgsql_platform')->table('tickets')->where('id', $ticket->id)->update(['queue_id' => $queueB, 'department_id' => $b]);
        bindTenant($scene->tenant);
        $life = TicketTimeline::load($ticket->id, app(EventTime::class));
        $at = static fn (int $day, string $time): array => array_slice($life->dims((int) round(strtotime($w->at($w->day($day, $time))) * 1_000_000)), 0, 2);

        expect([$at(0, '10:00:00'), $at(1, '10:00:00'), $at(2, '12:00:00')])->toBe([
            ['departmentId' => $a, 'queueId' => $queueA], ['departmentId' => $a, 'queueId' => $queueA], ['departmentId' => $b, 'queueId' => $queueB],
        ]);
    });
});

it('says with every place in a queue which department the ticket had and has (Doc 11 FR-19)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $w = $scene->week->world;
        [$a, $queueA] = $w->department('Deposits A');
        $ticket = $w->ticket($w->day(0, '09:00:00'), $w->chat($w->customer('Placed')), ['department_id' => $a])->save();
        bindTenant($scene->tenant);
        app(PlaceInQueue::class)->place(Ticket::query()->findOrFail($ticket->id), $queueA, null, 'routing:automation', Move::RoutingRun);
        $told = json_decode((string) DB::table('outbox')->where('name', 'ticket.waiting')->where('payload->ticket_id', $ticket->id)->value('payload'), true);

        expect($told)->toMatchArray(['queue' => $queueA, 'old_department_id' => $a, 'new_department_id' => Ticket::query()->findOrFail($ticket->id)->department_id]);
    });
});
