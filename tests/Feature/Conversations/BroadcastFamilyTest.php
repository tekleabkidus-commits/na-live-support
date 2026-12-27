<?php

declare(strict_types=1);

use App\Events\Conversations\RealtimePush;
use App\Events\Webchat\WidgetConfigPush;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| ADR 0023 — live-screen pushes ride a queue somebody reads
|--------------------------------------------------------------------------
|
| Laravel queues a broadcast on `default` unless the event says otherwise, and no
| Horizon supervisor reads `default` — so every push waited there for ever. The
| delivery to a real Reverb is tests/Integration/BroadcastDeliveryTest.php.
|
*/

it('both broadcast events are queued on the supervised `broadcasts` family', function (): void {
    Queue::fake();

    RealtimePush::dispatch('tenant.fixture.user.fixture', 'fixture.event', ['v' => 1]);
    WidgetConfigPush::dispatch((string) Str::uuid7(), 1, (string) Str::uuid7());

    Queue::assertPushedOn('broadcasts', BroadcastEvent::class, static fn (BroadcastEvent $job): bool => $job->event instanceof RealtimePush);
    Queue::assertPushedOn('broadcasts', BroadcastEvent::class, static fn (BroadcastEvent $job): bool => $job->event instanceof WidgetConfigPush);

    foreach (['production', 'local'] as $environment) {
        expect(config("horizon.environments.{$environment}.broadcasts.maxProcesses"))
            ->toBe(1, "{$environment}: a second process would let a later frame overtake an earlier one");
    }
});

it('a broadcast event added later cannot fall back to the unread `default` queue', function (): void {
    $supervised = array_merge(...array_column((array) config('horizon.defaults'), 'queue'));
    expect($supervised)->toContain('broadcasts')->not->toContain('default');

    $checked = 0;
    foreach (Symfony\Component\Finder\Finder::create()->files()->in(app_path('Events'))->name('*.php') as $file) {
        $class = 'App\\Events\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
        if (! is_subclass_of($class, ShouldBroadcast::class)) {
            continue;
        }

        $event = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $queue = method_exists($event, 'broadcastQueue') ? $event->broadcastQueue() : 'default';
        expect(in_array($queue, $supervised, true))->toBeTrue("{$class} broadcasts on `{$queue}`, which no Horizon supervisor reads");
        $checked++;
    }

    expect($checked)->toBeGreaterThanOrEqual(2, 'the scan found no broadcast events — it proves nothing');
});

it('the server pushes to the internal Reverb address, never to the host a browser dials', function (): void {
    // .env.example and CI set REVERB_HOST=localhost for the browser.
    expect(config('broadcasting.connections.reverb.options.host'))
        ->toBe(config('services.reverb.internal_host'))
        ->not->toBe('localhost')
        ->and((string) config('broadcasting.connections.reverb.options.port'))->toBe((string) config('services.reverb.internal_port'));
});
