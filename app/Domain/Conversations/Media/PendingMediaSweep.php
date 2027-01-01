<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Media;

use App\Domain\Conversations\Storage\MessageRepository;
use App\Jobs\Conversations\FetchInboundMedia;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finds a customer's photo, voice note or file that nobody is bringing in any more, and sends its
 * job again (Doc 04 FR-10 step 5, FS-02).
 *
 * WHY IT CAN HAPPEN. FetchInboundMedia runs once, and a held item (EC-11) waits for a delayed job. When the
 * worker dies, the database goes away in that moment or the queue loses its data, there is no job any more.
 *
 * WHAT IT TAKES — for the bound tenant, in database time (C-11): an item that is not at its end
 * (`pending`, `scanning`) of a message that is not quarantined (FR-11: those are never fetched), and that gave no
 * sign for WAIT_MINUTES. A sign is: the message came, an attempt started, or this sweep asked. An attempt cannot
 * last that long (the media queue ends a job after 120 seconds), and a held item is tried again after 60 seconds.
 *
 * THE END is not decided here. MediaPipeline counts every attempt when it starts and settles the item after the
 * third (NFR-05); it keeps a second worker away, and it does not start one attempt right after the other. When a job
 * of this sweep runs, it asks the same question again: a file that gave a sign meanwhile (it is on hold, and its own
 * next job is on its way) is left alone and loses no try. The sweep asks for such an item again after
 * 5 minutes, then 10, 20, … up to 160.
 */
final class PendingMediaSweep
{
    public const WAIT_MINUTES = 5;

    /** The condition of the index messages_media_open_index, word for word: the planner compares it. */
    private const OPEN = <<<'SQL'
        NOT m.quarantined AND (m.media @> '[{"scan_status": "pending"}]'::jsonb OR m.media @> '[{"scan_status": "scanning"}]'::jsonb)
        SQL;

    /** Which tenants have such a message at all (the walk's candidate list). */
    public const TENANTS_WITH_OPEN_MEDIA = 'SELECT m.tenant_id FROM messages m WHERE '.self::OPEN
        .' AND m.created_at < now() - make_interval(mins => '.self::WAIT_MINUTES.')';

    private const DUE = 'SELECT m.id AS message_id, (i.position - 1)::int AS item_index, coalesce((i.item->>\'asked\')::int, 0) AS asked
          FROM messages m
         CROSS JOIN LATERAL jsonb_array_elements(m.media) WITH ORDINALITY AS i (item, position)
         WHERE '.self::OPEN.'
           AND m.created_at < now() - make_interval(mins => :wait)
           AND i.item->>\'scan_status\' IN (\'pending\', \'scanning\')
           AND greatest(m.created_at, (i.item->>\'attempt_at\')::timestamptz, (i.item->>\'asked_at\')::timestamptz)
               < now() - make_interval(mins => :wait * (2 ^ least(coalesce((i.item->>\'asked\')::int, 0), 5))::int)
         ORDER BY m.created_at, m.id, i.position
         LIMIT :limit';

    public function __construct(
        private readonly TenantContext $context,
        private readonly MessageRepository $messages,
    ) {}

    /**
     * One pass for the bound tenant.
     *
     * @return int how many items were sent in again
     */
    public function sweep(int $limit): int
    {
        $tenantId = $this->context->tenantId();
        /** @var list<object{message_id: string, item_index: int, asked: int}> $due */
        $due = DB::select(self::DUE, ['wait' => self::WAIT_MINUTES, 'limit' => max(1, $limit)]);
        $sent = 0;

        foreach ($due as $row) {
            $message = $this->messages->findById($row->message_id);
            if ($message === null) {
                continue;
            }

            try {
                // The tenant is named: on the sync driver the job before this one has already come and gone.
                $job = (new FetchInboundMedia($row->message_id, $row->item_index))->onQueue('media');
                $job->tenantId = $tenantId;
                $job->sentAgain = true;
                dispatch($job);
            } catch (Throwable $e) {
                // The queue did not take it, and will not take the others now: nothing is noted, the next pass tries again.
                Log::error('media sweep: the queue did not take an item', ['message_id' => $row->message_id, 'exception' => $e::class]);

                break;
            }

            $this->messages->updateMediaItem($message, $row->item_index, ['asked' => $row->asked + 1], stampedAt: 'asked_at');
            $sent++;
        }

        if ($sent > 0) {
            Log::warning('media items that nobody was bringing in were sent in again', ['metric' => 'media.swept', 'count' => $sent]);
        }

        return $sent;
    }
}
