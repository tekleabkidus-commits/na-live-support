<?php

declare(strict_types=1);

namespace App\Jobs\Ai;

use App\Domain\Ai\Media\ReadingWait;
use App\Domain\Ai\Pipeline\InboundClassification;
use App\Domain\Ai\Pipeline\TicketlessSweep;
use App\Domain\Ai\Rg\RgLanding;
use App\Domain\Conversations\Inbound\CustomerBurst;
use App\Domain\Conversations\Inbound\MessageTurnLock;
use App\Domain\Conversations\Inbound\SelfService;
use App\Jobs\OutboxConsumer;
use Illuminate\Support\Facades\DB;

/**
 * Doc 09's FR-10-step-6 SUBSCRIBER (the Doc 04 fan-out contract): classify
 * the inbound burst AFTER persistence — a durable ADR 0011 consumer on
 * message.received, ai queue (a customer may be waiting on the turn this
 * classification routes).
 *
 * THIS JOB DOES THE WAITING of Doc 04 EC-01's 2 s debounce: every message's
 * job is held back until nothing newer can join its burst, and only then asks
 * who speaks for the burst. Asked at once, the first half of every burst would
 * be answered on its own.
 *
 * IDEMPOTENT ON event_id (C-09) two ways: a redelivery re-reads the event
 * and finds its message already carries a decision for this event's
 * message (the message_id-keyed existence check below), and a superseded
 * message stays superseded however often it is asked (CustomerBurst reads
 * stored rows only). One decision is looked at twice: a responsible-gaming
 * override that was decided and not finished is finished (RgLanding).
 */
final class ClassifyInboundMessage extends OutboxConsumer
{
    private const BUSY_RETRY_SECONDS = 10;

    private const LOOK_FOR_READING_SECONDS = 5;

    /**
     * Set by TicketlessSweep only: this copy is a second try for a message that had no
     * ticket and no answer a moment ago. It looks again before it acts.
     */
    public bool $onlyIfStillWaiting = false;

    public function handle(InboundClassification $classification): void
    {
        /** @var object{name: string, payload: string}|null $event */
        $event = DB::table('events')->where('id', $this->eventId)->first();
        if ($event === null || $event->name !== 'message.received') {
            return;
        }

        $payload = json_decode($event->payload, true);
        $messageId = is_array($payload) && is_string($payload['message_id'] ?? null) ? $payload['message_id'] : null;
        if ($messageId === null) {
            return;
        }

        // C-11: the queue's delay runs on the servers' clocks; the database's decides.
        $early = app(CustomerBurst::class)->secondsUntilFinal($messageId);
        if ($early > 0 && $this->job !== null) {
            $this->release($early + 1);

            return;
        }

        // The channel's self-service answers this message. Only the customer's own words are read
        // on, for gambling harm (FR-13); InboundClassification carries out no other route for them.
        $mark = SelfService::markOf($messageId);
        if ($mark !== null) {
            if ($this->onlyIfStillWaiting && ($mark['done'] ?? false) !== true) {
                app(SelfService::class)->answer($messageId);
            }
            if (($mark['words'] ?? false) !== true) {
                return;
            }
        }

        // FR-05 comes before FR-06: a receipt or a voice message is read first. A new copy, because a wait is not a
        // failed try; it finds the decision that is there already, or makes it (C-09).
        if ($this->job !== null && app(ReadingWait::class)->isOn($messageId)) {
            $next = new self($this->eventId);
            $next->onlyIfStillWaiting = $this->onlyIfStillWaiting;
            dispatch($next->delay(self::LOOK_FOR_READING_SECONDS));

            return;
        }

        // One worker at a time per message: "is it decided?" and "decide it" are one step.
        $unfinished = null;
        $ran = MessageTurnLock::run($messageId, function () use ($classification, $messageId, $mark, &$unfinished): void {
            // C-09: a redelivered event whose message already produced a
            // classification decision changes nothing. A rule's refresh row (P-CLS)
            // is not that decision: it executed no route, so it answered nobody.
            /** @var object{id: string, action: ?string, conversation_id: ?string}|null $already */
            $already = DB::table('ai_decisions')
                ->where('message_id', $messageId)
                ->where('task', 'classify_message')
                ->whereNull('request_payload->refresh')
                ->orderBy('created_at')->orderBy('id')
                ->first(['id', 'action', 'conversation_id']);

            if ($already !== null) {
                // Decided is not done: the try before this one can have stopped in the middle of the
                // responsible-gaming route (FR-13). Then the stored decision is carried out.
                if ($already->action === 'rg_override' && $already->conversation_id !== null && ! app(RgLanding::class)->complete($already->id, $already->conversation_id)) {
                    $unfinished = $already->id;
                }

                return;
            }

            if (! $this->onlyIfStillWaiting || $mark !== null || TicketlessSweep::stillWaits($messageId)) {
                $classification->classify($messageId);
            }
        });

        // After the lock is given back: that job takes it itself, and has tries of its own.
        if (is_string($unfinished)) {
            ResumeHandoff::dispatch($unfinished);
        }

        // Another copy is at work on this message. Look again when it is done; it will
        // have decided, and this one then changes nothing.
        if (! $ran && $this->job !== null) {
            $this->release(self::BUSY_RETRY_SECONDS);
        }
    }

    protected function queueFamily(): string
    {
        return 'ai';
    }

    /** One more than the debounce: the queue counts whole seconds, so its "2" can be barely over 1. */
    protected function delaySeconds(): int
    {
        return CustomerBurst::DEBOUNCE_SECONDS + 1;
    }
}
