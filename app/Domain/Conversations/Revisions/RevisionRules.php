<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Revisions;

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\LimitsRevisions;
use App\Domain\Conversations\Adapters\SupportsDelete;
use App\Domain\Conversations\Adapters\SupportsEdit;
use App\Domain\Customers\Blocking\CustomerSendGuard;
use App\Domain\Modules\ModuleGate;
use App\Models\Conversation;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Support\Facades\DB;

/**
 * May this person change or take back this sent message now (Doc 04 FR-22, FR-23, ADR 0084)? The menu on the
 * bubble and the two doors ask the same question here, so the page never offers what the door refuses.
 *
 * Doc 16: new words for the customer wait for the same switches as a new reply. Taking a message back brings the
 * customer nothing, and it is what a person wants at such a moment, so it stays possible.
 */
final class RevisionRules
{
    public function __construct(
        private readonly AdapterRegistry $registry,
        private readonly CapabilityMapProvider $verdicts,
        private readonly CustomerSendGuard $customerGuard,
        private readonly ModuleGate $modules,
    ) {}

    /**
     * For each message a RevisionRefused reason, or null when it is allowed. The age is the database's (C-11).
     *
     * @param  list<string>  $messageIds
     * @return array<string, array{edit: string|null, delete: string|null, seconds_left: int|null}>
     */
    public function of(Conversation $conversation, User $viewer, array $messageIds): array
    {
        if ($messageIds === [] || ! in_array($conversation->channel, $this->registry->channels(), true)) {
            return []; // nothing to ask, or a channel this installation no longer has: the chat is read only
        }

        $adapter = $this->registry->adapter($conversation->channel);
        $capabilities = $adapter->capabilities();
        $canEdit = $capabilities->supportsEdit && $adapter instanceof SupportsEdit;
        $canDelete = $capabilities->supportsDelete && $adapter instanceof SupportsDelete;
        $limit = $adapter instanceof LimitsRevisions ? $adapter->revisableForSeconds() : null;
        $mayDelete = $this->verdicts->verdictFor($viewer, 'telegram.message.delete')->allowed;
        $blocked = $conversation->state === 'blocked' || $this->customerGuard->refuses((string) $conversation->customer_id);

        $stopped = match (true) {
            $this->modules->sendsHeld() => RevisionRefused::HELD,
            ! $this->modules->channelOn($conversation->channel) => RevisionRefused::CHANNEL_OFF,
            default => null,
        };

        /** @var list<object{id: string, author_type: string, author_id: string|null, sent: bool, by_phone: bool, age: int}> $rows */
        $rows = DB::table('messages')
            ->where('conversation_id', $conversation->identifier())
            ->whereIn('id', $messageIds)
            ->selectRaw("id, author_type, author_id,
                (direction = 'out' AND NOT is_internal AND deleted_at IS NULL AND kind <> 'sticker' AND delivery_state IN ('sent', 'delivered')) AS sent,
                (channel_meta->>'reported_agent_type' IS NOT NULL) AS by_phone,
                floor(extract(epoch FROM clock_timestamp() - created_at))::int AS age")
            ->get()->all();

        $rules = [];
        foreach ($rows as $row) {
            $left = $limit === null ? null : max(0, $limit - $row->age);
            $either = match (true) {
                $row->author_type === 'ai' => RevisionRefused::AI,
                $row->author_type !== 'agent' || $row->by_phone => RevisionRefused::NOT_YOURS,
                ! $row->sent => RevisionRefused::NOT_SENT,
                default => null,
            };
            $late = $left === 0 ? RevisionRefused::TOO_LATE : null;

            $rules[$row->id] = [
                'edit' => $either ?? match (true) {
                    $row->author_id !== $viewer->identifier() => RevisionRefused::NOT_YOURS,
                    ! $canEdit => RevisionRefused::CHANNEL_CANNOT,
                    $blocked => RevisionRefused::BLOCKED,
                    default => $late ?? $stopped,
                },
                'delete' => $either ?? match (true) {
                    ! $mayDelete => RevisionRefused::NOT_ALLOWED,
                    ! $canDelete => RevisionRefused::CHANNEL_CANNOT,
                    default => $late,
                },
                'seconds_left' => $left,
            ];
        }

        return $rules;
    }
}
