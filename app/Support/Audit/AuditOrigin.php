<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * Where an audited action comes from: a request with its IP and browser, or a queued job that
 * works for somebody (Doc 17 FR-01, BR-05; Doc 03 SEC-06).
 *
 * The queue tells this class when a job starts and ends, so no job has to say it. A `sync` job
 * runs inside the request that made it and is not counted as one.
 */
final class AuditOrigin
{
    private static int $jobs = 0;

    /** @var array{type: string, id: string|null, label: string|null}|null */
    private static ?array $behalf = null;

    public static function listen(): void
    {
        Event::listen(JobProcessing::class, static function (JobProcessing $event): void {
            if ($event->connectionName !== 'sync') {
                self::$jobs++;
            }
        });
        Event::listen(JobAttempted::class, static function (JobAttempted $event): void {
            if ($event->connectionName !== 'sync') {
                self::$jobs = max(0, self::$jobs - 1);
            }
        });
    }

    public static function inJob(): bool
    {
        return self::$jobs > 0;
    }

    /** @return array{type: string, id: string|null, label: string|null}|null */
    public static function onBehalfOf(): ?array
    {
        return self::$behalf;
    }

    /**
     * Everything written by $work was done for this person.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function actingFor(string $userId, ?string $label, callable $work): mixed
    {
        $before = self::$behalf;
        self::$behalf = ['type' => AuditActor::Staff->value, 'id' => $userId, 'label' => $label];

        try {
            return $work();
        } finally {
            self::$behalf = $before;
        }
    }

    /**
     * IP and browser of a member of staff. Both are null outside a request, and in one that a
     * customer or a channel made: an entry can never be changed, so a customer's address must not
     * get into it, whoever is named as the actor.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function client(): array
    {
        $request = request();
        if (self::inJob() || $request->route() === null || $request->is('api/widget/*', 'api/webhooks/*', 'w/*')) {
            return [null, null];
        }
        $agent = $request->userAgent();

        return [$request->ip(), $agent === null ? null : Str::limit(mb_scrub($agent, 'UTF-8'), 500, '')];
    }
}
