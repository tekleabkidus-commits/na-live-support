<?php

declare(strict_types=1);

use App\Domain\Routing\Estimator\Counters;
use App\Domain\Routing\Estimator\Estimator;
use App\Domain\Routing\Estimator\QueueWaitVariable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;

/*
|--------------------------------------------------------------------------
| The wait phrase must not take the hand-over down with it (Doc 11 FR-13, Doc 09 FR-12)
|--------------------------------------------------------------------------
|
| HandoffDecision builds the customer's "an agent will be with you in …" text INSIDE the
| transaction that makes the ticket. The phrase reads counters from the fast cache
| ("volatile" Redis). When that cache did not answer, the read threw, and the ticket was
| rolled back with it: a customer without a ticket because a sentence could not be
| estimated. A cache is never the truth (C-07) — without it the phrase is the longest
| band, which promises nothing that may not be kept.
|
*/

it('answers the longest band when the fast cache is away, instead of throwing', function (): void {
    [$tenant, $conversation] = ticketFixture('new');
    departmentFixture();
    $variable = app(QueueWaitVariable::class);

    // The control: with the cache there, a phrase comes back.
    expect($variable->forConversation($conversation->identifier(), 'en'))->toBeString();

    // The fast cache is away: every use of the "volatile" connection fails, as a refused
    // connection does. Everything else keeps its real Redis.
    $real = app(RedisFactory::class);
    app()->instance(RedisFactory::class, new class($real) implements RedisFactory
    {
        public function __construct(private readonly RedisFactory $real) {}

        public function connection($name = null)
        {
            if ($name === 'volatile') {
                throw new RedisException('fixture: the fast cache is away');
            }

            return $this->real->connection($name);
        }
    });
    foreach ([QueueWaitVariable::class, Estimator::class, Counters::class] as $built) {
        app()->forgetInstance($built);
    }

    try {
        $phrase = app(QueueWaitVariable::class)->forConversation($conversation->identifier(), 'en');
    } finally {
        app()->instance(RedisFactory::class, $real);
        foreach ([QueueWaitVariable::class, Estimator::class, Counters::class] as $built) {
            app()->forgetInstance($built);
        }
    }

    expect($phrase)->toBe(__('routing.estimate.band.long', [], 'en'));
    unset($tenant);
});
