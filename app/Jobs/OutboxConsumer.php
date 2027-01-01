<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Middleware\HoldWhileModuleIsOff;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR 0011's consumer contract, as a TYPE rather than a convention.
 *
 * Every durable consumer the relay's dispatch map names extends this: constructed
 * from the EVENT ID ALONE (consumers re-read the event row — and re-fetch anything
 * it identifies — under their own tenant context, so nothing stale or private rides
 * the queue), TenantAware so the relay can stamp tenant + correlation from the
 * outbox row (C-14), and idempotent on event_id (C-09) — that last clause is the
 * one a type cannot carry, so each subclass's docblock must say HOW it is.
 *
 * The base class is what lets ConsumerRegistry be `list<class-string<self>>` and
 * the relay construct entries without reflection or hope.
 */
abstract class OutboxConsumer implements ShouldQueue
{
    use Queueable, TenantAware {
        TenantAware::middleware as private tenantMiddleware;
    }

    /** The FS-05 posture messaging established: three attempts, then dead-letter. */
    public int $tries = 3;

    final public function __construct(public readonly string $eventId)
    {
        $this->captureTenant();
        $this->onQueue($this->queueFamily());
        $this->delay($this->delaySeconds());
    }

    /**
     * Doc 16 FR-12: after the company is bound, and before the work, the consumer's module is
     * asked. Off means the event waits (EC-06); this job is then done.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [...$this->tenantMiddleware(), new HoldWhileModuleIsOff];
    }

    /** The Horizon family this consumer runs on (Doc 01's per-family supervisors). */
    abstract protected function queueFamily(): string;

    /** The events of this name that were published after this one; the caller says about what. */
    protected function newer(string $event): Builder
    {
        return DB::table('outbox')->where('name', $event)
            ->where('id', '>', fn (Builder $own): Builder => $own->from('outbox')->where('event_id', $this->eventId)->select('id'));
    }

    /**
     * The event came late and something newer already decided: nothing is done, and one line says so.
     *
     * @param  array<string, string>  $about  whose event it was: ids, never content
     */
    protected function overtaken(string $event, array $about): void
    {
        Log::info('outbox.event_overtaken', ['event_id' => $this->eventId, 'event' => $event, 'consumer' => class_basename($this)] + $about);
    }

    /** Seconds the queue holds the job back. Only a consumer whose spec names a wait has one. */
    protected function delaySeconds(): ?int
    {
        return null;
    }
}
