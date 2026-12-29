<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ViewZsets;
use App\Domain\Inbox\Realtime\CountPusher;
use App\Events\Conversations\RealtimePush;
use App\Jobs\Inbox\PushViewCount;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

/*
|--------------------------------------------------------------------------
| Doc 07 T-03 — two tickets that arrive together: the LAST count is sent too
|--------------------------------------------------------------------------
*/

/** @return list<int> the counts pushed so far */
function pushedCounts(): array
{
    return Event::dispatched(RealtimePush::class)
        ->filter(fn (array $a): bool => $a[0]->eventName === 'inbox.view_count')
        ->map(fn (array $a): int => $a[0]->payload['count'])->values()->all();
}

function throttleIsOver(string $tenantId): void
{
    Redis::connection('volatile')->del("t:{$tenantId}:viewcount:throttle:unassigned");
}

it('many quick changes make ONE job, after the two seconds, and it sends the server\'s own count once', function (): void {
    Event::fake([RealtimePush::class]);
    Queue::fake();
    $tenantId = createTenant()->identifier();
    $counts = app(CountPusher::class);
    $zsets = app(ViewZsets::class);
    $ticket = fn () => (string) Illuminate\Support\Str::uuid7();

    $zsets->add('unassigned', $ticket(), 1);
    $counts->onDelta('unassigned');
    foreach (range(1, 20) as $n) {
        $zsets->add('unassigned', $ticket(), $n + 1);
        $counts->onDelta('unassigned');
    }

    expect(pushedCounts())->toBe([1]);
    Queue::assertPushed(PushViewCount::class, 1);
    /** @var PushViewCount $job */
    $job = Queue::pushed(PushViewCount::class)->sole();
    expect($job->queue)->toBe('broadcasts')
        ->and($job->delay)->toBeGreaterThan(2);

    throttleIsOver($tenantId);
    $job->handle($counts);
    expect(pushedCounts())->toBe([1, 21]);

    $job->handle($counts); // a second delivery of the same job (C-09)
    expect(pushedCounts())->toBe([1, 21]);
});

it('a newer push that already carried the count makes the held-back one unnecessary, and later changes get a job of their own', function (): void {
    Event::fake([RealtimePush::class]);
    Queue::fake();
    $tenantId = createTenant()->identifier();
    $counts = app(CountPusher::class);

    $counts->onDelta('unassigned');
    $counts->onDelta('unassigned');   // held back: job one
    throttleIsOver($tenantId);
    $counts->onDelta('unassigned');   // sent at once, with the count job one was for
    $counts->onDelta('unassigned');   // held back again: job two
    expect(pushedCounts())->toHaveCount(2);
    Queue::assertPushed(PushViewCount::class, 2);

    $counts->pushHeldBack('unassigned');      // job one, while the throttle stands
    expect(pushedCounts())->toHaveCount(2);
    throttleIsOver($tenantId);
    $counts->pushHeldBack('unassigned');      // job two
    expect(pushedCounts())->toHaveCount(3);
});
