<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Conversations\Storage\ConversationRepository;
use App\Models\Conversation;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A chat has one ticket slot (Doc 06 FR-10), and a ticket that ends gives it back. This frees the slots that ended
 * tickets still held from before that was so. Run by a person, never by the scheduler: first with `--dry-run`, which
 * changes nothing and prints per company how many chats it is about.
 *
 * It opens no ticket. It says in how many of those chats the customer wrote after the ticket had ended: a person
 * has to look at them.
 */
final class TicketsFreeEndedSlots extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'tickets:free-ended-slots {--dry-run : only print how many chats per company would be freed}';

    protected $description = 'Give back the ticket slot of a chat whose ticket has ended (Doc 06 FR-10)';

    private const ENDED = "t.status IN ('resolved', 'closed', 'spam')";

    private const HELD = <<<'SQL'
        SELECT c.id, t.id AS ticket_id,
               EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id = c.id AND m.direction = 'in' AND m.author_type = 'customer'
                          AND m.created_at > t.last_status_changed_at) AS wrote_after
          FROM conversations c
          JOIN tickets t ON t.id = c.open_ticket_id AND %s
         ORDER BY c.id
        SQL;

    public function handle(TenantContext $context, ConversationRepository $conversations, AuditLogger $audit): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $total = 0;

        $failed = $this->visitActiveTenants(
            'slots that ended tickets still hold',
            'SELECT c.tenant_id FROM conversations c JOIN tickets t ON t.id = c.open_ticket_id AND '.self::ENDED,
            function () use ($context, $conversations, $audit, $dryRun, &$total): void {
                /** @var list<object{id: string, ticket_id: string, wrote_after: bool}> $held */
                $held = DB::select(sprintf(self::HELD, self::ENDED));
                $freed = $wroteAfter = 0;

                foreach ($held as $row) {
                    if (! $dryRun && ! $this->free($row->id, $row->ticket_id, $conversations, $audit)) {
                        continue;
                    }
                    $freed++;
                    $wroteAfter += (int) $row->wrote_after;
                }

                $total += $freed;
                $this->line(sprintf(
                    'company %s: %d chat(s) %s; in %d of them the customer wrote after the ticket ended',
                    $context->tenantId(), $freed, $dryRun ? 'would be freed' : 'freed', $wroteAfter,
                ));
            },
        );

        $this->info(sprintf('%s%d chat(s) in all', $dryRun ? 'dry run: ' : '', $total));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Asked again under the chat's lock: the ticket may have been opened again since the list was read. */
    private function free(string $chatId, string $ticketId, ConversationRepository $conversations, AuditLogger $audit): bool
    {
        return DB::transaction(function () use ($chatId, $ticketId, $conversations, $audit): bool {
            /** @var Conversation|null $chat */
            $chat = Conversation::query()->whereKey($chatId)->lockForUpdate()->first();
            $ended = DB::selectOne('SELECT 1 FROM tickets t WHERE t.id = ? AND '.self::ENDED, [$ticketId]) !== null;

            if ($chat === null || ! $ended || ! $conversations->releaseOpenTicket($chat, $ticketId)) {
                return false;
            }
            $audit->record('conversation.slot_freed', 'conversation', $chatId, AuditActor::System, ['conversation_id' => $chatId, 'ticket_id' => $ticketId]);

            return true;
        });
    }
}
