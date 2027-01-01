<?php

declare(strict_types=1);

use App\Domain\Reports\Query\DrillDown;
use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Store\Filler;
use App\Jobs\Reports\ReportTouchConsumer;
use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Database\Seeders\Support\GoldenWeek;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 08 BR-03, Doc 15 P15-14 (SEC-01, NFR-07) — a responsible-gaming case is absent from the reports, not hidden in them
|--------------------------------------------------------------------------
|
| The golden week gets one more case, in the queue for such cases. Whoever may not see them must read exactly the week without
| it: every number, list, choice, file and API answer. `GoldenWeek::expected()` is that week, worked out by hand.
|
*/

const RG_WORD = 'Carefold';

/** What the work on a case leaves behind and what says nothing about any case: a person was at work, a chat was open. */
const RG_SAYS_NOTHING = ['telegram.active_chats', 'agent.active_time', 'agent.tickets_per_active_hour'];

/** @return array{0: string, 1: string} the queue and the ticket */
function rgCase(GoldenScene $scene): array
{
    $w = $scene->week->world;
    [$department, $queue] = $w->department(RG_WORD, 4, rg: true);
    $customer = $w->customer(RG_WORD);
    $chat = $w->chat($customer, 'telegram', $scene->week->bot);
    $on = static fn (string $time): string => $w->day(3, $time);
    $w->message($on('08:00:00'), $chat, 'customer', kind: 'photo');
    $ticket = $w->ticket($on('08:00:00'), $chat, ['department_id' => $scene->week->payments, 'tags' => [RG_WORD], 'subject' => RG_WORD])
        ->waits($on('08:01:00'), $queue)->assigned($on('08:20:00'), $scene->week->biruk)->reply($on('08:30:00'), $scene->week->biruk)->escalated($on('08:40:00'))->resolved($on('09:00:00'), $scene->week->biruk)
        ->sla($scene->week->policy, 'Golden', 'first_response', $on('08:00:00'), 600, met: $on('08:30:00'), breached: $on('08:10:00'), warned: $on('08:08:00'))->save();
    $w->rating($on('09:01:00'), $customer, $ticket->id, $chat, 'human', 1, $on('09:30:00'));
    $w->sms($on('09:40:00'), 'skipped', ['skip_reason' => 'rg_flagged', 'customer_id' => $customer]);
    $w->sms($on('09:41:00'), 'delivered', ['sent_at' => $w->at($on('09:41:00')), 'delivered_at' => $w->at($on('09:41:10')), 'segments' => 1, 'ticket_id' => $ticket->id, 'customer_id' => $customer]);
    $w->decision($on('08:31:00'), $chat, 'copilot', 'draft_reply', 'low_confidence_locked', ['ticket_id' => $ticket->id, 'tokens_in' => 500]);

    return [$queue, $ticket->id];
}

/** Everything a manager may do in reports, but one thing. */
function rgStranger(GoldenScene $scene): User
{
    bindTenant($scene->tenant);
    $role = Role::query()->create(['name' => 'Manager', 'color' => 'role-agent', 'permissions' => ['reports.view', 'reports.export', 'reports.agents.individual', 'tickets.view'], 'scopes' => array_fill_keys(['tickets', 'conversations', 'customers', 'reports'], 'All')]);
    $user = User::factory()->create(['name' => 'Manager']);
    $user->forceFill(['role_id' => $role->getKey()])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($user);

    return $user;
}

/** @return array<string, array{want: float|int|null, got: float|null}> where the numbers of this person are not those of the week without the case */
function rgTraces(GoldenScene $scene, User $user): array
{
    bindTenant($scene->tenant);
    $out = [];
    foreach (GoldenWeek::expected() as $key => $want) {
        $got = app(MetricQuery::class)->total($key, $scene->range(), ReportFilters::none(), $scene->viewer($user))->value;
        if (! in_array($key, RG_SAYS_NOTHING, true) && ($got === null || abs($got - (float) $want) > 0.00001)) {
            $out[$key] = ['want' => $want, 'got' => $got];
        }
    }

    return $out;
}

it('leaves the case out of every number, list, choice, file and API answer of whoever may not know of it (Doc 08 BR-03, P15-14)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        Storage::fake('media');
        config(['media.disk' => 'media']);
        [$queue] = rgCase($scene);
        app(Filler::class)->fill();
        $scene->count();
        $stranger = rgStranger($scene);

        expect(rgTraces($scene, $stranger))->toBe([]);
        // The boss may see it, and there it is: in the ticket numbers, the SLA, the ratings, the messages, the SMS and the AI.
        expect(array_keys(rgTraces($scene, $scene->boss)))->toContain('tickets.created', 'agent.resolved', 'queue.volume_in', 'sla.breaches', 'csat.human.count', 'telegram.messages_in', 'telegram.media', 'sms.sent', 'sms.skipped', 'ai.tokens', 'ai.unanswered', 'agent.escalated');

        $ask = ['preset' => 'custom', 'from' => $scene->week->world->day(0, ''), 'to' => $scene->week->world->day(6, ''), 'compare' => 'none'];
        $answers = static function (User $user) use ($scene, $ask, $queue): array {
            $get = static fn (string $path): string => (string) test()->actingAs($user, 'staff')->getJson('https://localhost/reports/'.$path)->getContent();
            $seen = [];
            foreach (['queue', 'tag', 'reason', 'channel'] as $dimension) {
                $seen['choices '.$dimension] = $get('data/choices/'.$dimension);
            }
            foreach (['agent', 'team', 'customer', 'sla', 'sms'] as $family) {
                $seen[$family] = $get($family.'/panels?'.http_build_query($ask));
            }
            $seen['chip'] = $get('data/list?'.http_build_query($ask + ['metric' => 'tickets.created', 'filters' => ['queue' => [$queue]]]));
            bindTenant($scene->tenant);
            $token = $scene->apiKey($user);
            $seen['api'] = (string) $scene->api($token, 'queue.volume_in', $ask + ['by' => 'queue'])->getContent();
            bindTenant($scene->tenant);
            $seen['file'] = implode("\n", $scene->fileOf(['kind' => 'report', 'key' => 'team'], $ask, $user));
            $seen['files'] = implode("\n", array_map(static fn (string $path): string => (string) Storage::disk('media')->get($path), Storage::disk('media')->allFiles()));
            Storage::disk('media')->delete(Storage::disk('media')->allFiles());

            return $seen;
        };
        $word = static fn (string $answer): bool => str_contains($answer, RG_WORD) || str_contains($answer, 'rg_flagged') || str_contains($answer, 'Responsible');
        $boss = $answers($scene->boss);
        expect(array_keys(array_filter($boss, $word)))->toContain('choices queue', 'choices tag', 'team', 'api', 'files', 'chip'); // the test can see it
        // Departments are the company's own structure and no case; the department keeps its name, the queue inside it does not show.
        expect(array_keys(array_filter($answers($stranger), $word)))->toBe([]);

        // BR-06: the lists are as long as the numbers, for both of them.
        foreach (app(MetricRegistry::class)->all() as $metric) {
            if ($metric->live() || $metric->kind !== 'value' || $metric->of->op !== 'count') {
                continue;
            }
            foreach ([$stranger, $scene->boss] as $user) {
                bindTenant($scene->tenant);
                $number = app(MetricQuery::class)->total($metric->key, $scene->range(), ReportFilters::none(), $scene->viewer($user))->value;
                expect((float) app(DrillDown::class)->page($metric->key, 'value', $scene->range(), ReportFilters::none(), $scene->viewer($user), $user, 'en')['total'])->toBe($number, $metric->key);
            }
        }
    });
});

it('takes an ordinary ticket out, with everything counted before, at the moment it becomes such a case (P15-14, FR-04)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        [, $care] = $scene->week->world->department(RG_WORD, 4, rg: true);
        $stranger = rgStranger($scene);
        expect(rgTraces($scene, $stranger))->toBe([]);

        $ticket = $scene->week->tickets['seven'];
        $event = $scene->week->world->event($scene->week->world->day(6, '12:00:00'), 'ticket.waiting', ['ticket_id' => $ticket->id, 'conversation_id' => $scene->week->chats['seven'], 'queue' => $care, 'position' => 1]);
        app()->call([new ReportTouchConsumer($event), 'handle']);
        $scene->count();

        $created = static fn (User $user): ?float => app(MetricQuery::class)->total('tickets.created', $scene->range(), ReportFilters::none(), $scene->viewer($user))->value;
        $messages = static fn (User $user): ?float => app(MetricQuery::class)->total('telegram.messages_in', $scene->range(), ReportFilters::none(), $scene->viewer($user))->value;
        expect([$created($scene->boss), $created($stranger)])->toBe([8.0, 7.0])
            ->and([$messages($scene->boss), $messages($stranger)])->toBe([8.0, 6.0]); // its two messages went with it
    });
});

it('takes out everything that ever waited in a queue, once somebody marks that queue as one for such cases (P15-14, FR-04)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $stranger = rgStranger($scene);
        $created = static fn (User $user): ?float => app(MetricQuery::class)->total('tickets.created', $scene->range(), ReportFilters::none(), $scene->viewer($user))->value;
        expect([$created($scene->boss), $created($stranger)])->toBe([8.0, 8.0]);

        DB::connection('pgsql_platform')->table('queues')->where('id', $scene->week->supportQueue)->update(['is_rg' => true]);
        $event = $scene->week->world->event($scene->week->world->day(8, '12:00:00'), 'org.queue.updated', ['queue_id' => $scene->week->supportQueue, 'changed' => ['is_rg']]);
        app()->call([new ReportTouchConsumer($event), 'handle']);
        $scene->count();
        // Tickets three and four waited there; four was moved to Payments later and is such a case all the same.
        expect([$created($scene->boss), $created($stranger)])->toBe([8.0, 6.0]);
    });
});

it('keeps an old case absent after its queue was replaced and deleted (P15-14, Doc 11 FR-18)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        [$queue, $ticket] = rgCase($scene);
        $scene->week->world->insert('audit_log', ['action_key' => 'routing.rg_routed', 'entity' => 'ticket', 'entity_id' => $ticket, 'actor_type' => 'system', 'payload' => ['ticket_id' => $ticket, 'rg_queue_id' => $queue, 'source' => 'flag'], 'occurred_at' => $scene->week->world->at($scene->week->world->day(20))]);
        DB::connection('pgsql_platform')->table('queues')->where('id', $queue)->update(['is_rg' => false, 'is_active' => false, 'deleted_at' => $scene->week->world->at($scene->week->world->day(20))]);
        app(Filler::class)->fill();
        $scene->count();
        expect(rgTraces($scene, rgStranger($scene)))->toBe([]);
    });
});

it('has no filter and no number that could bring spam, test traffic or such a case back in (NFR-07, AC-02, SEC-01)', function (): void {
    // The exclusion stands in the projection and in MetricQuery::scope; a report has no switch of its own for it.
    foreach (app(MetricRegistry::class)->all() as $metric) {
        expect($metric)->toBeInstanceOf(Metric::class)->and(array_intersect($metric->dimensions, ['rg', 'spam', 'test', 'sandbox']))->toBe([], $metric->key);
    }
    expect(fn () => ReportFilters::from(['rg' => ['true']]))->toThrow(InvalidArgumentException::class)->and(fn () => ReportFilters::from(['spam' => ['true']]))->toThrow(InvalidArgumentException::class);
});
