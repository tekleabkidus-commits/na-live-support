<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Domain\Notifications\NotificationGate;
use App\Domain\Notifications\Recipients;
use App\Jobs\OutboxConsumer;
use Illuminate\Support\Facades\DB;

/**
 * Doc 16's durable consumer: tells the people an event concerns, through the gate.
 *
 * C-09: idempotent on event_id. A bell row and a delivery are unique per event, person, category
 * and channel in the database, so the same event a second time adds nothing and sends nothing.
 */
final class NotifyConsumer extends OutboxConsumer
{
    protected function queueFamily(): string
    {
        return 'automation';
    }

    public function handle(Recipients $recipients, NotificationGate $gate): void
    {
        /** @var object{id: string, name: string, payload: string}|null $event */
        $event = DB::table('events')->where('id', $this->eventId)->first(['id', 'name', 'payload']);
        if ($event === null) {
            return;
        }
        /** @var array<string, mixed> $payload */
        $payload = json_decode($event->payload, true, 32, JSON_THROW_ON_ERROR);
        foreach ($recipients->of($event->name, $payload) as $notice) {
            $gate->tell($notice['category'], $notice['user'], $event->id, $notice['facts'], $notice['ticket']);
        }
    }
}
