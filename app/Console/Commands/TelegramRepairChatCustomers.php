<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Customers\Merge\MergeNotDone;
use App\Domain\Customers\Merge\MergeRunning;
use App\Domain\Customers\Repair\ChatCustomerRepair;
use App\Domain\Customers\Repair\ChatToCheck;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;
use PDOException;

/**
 * Checks and puts right the customer of Business chats: the person of that chat (Doc 05 FR-11, Doc 08 FR-10). Run by
 * a person, never by the scheduler: first with `--dry-run`, which changes nothing. It may be run again.
 *
 * The output holds ids and numbers only, no name and no reason why a chat is left for a person.
 */
final class TelegramRepairChatCustomers extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'telegram:repair-chat-customers {--dry-run : change nothing, only print what would be done}';

    protected $description = 'Check and put right the customer of Business chats (Doc 05 FR-11)';

    public function handle(TenantContext $context, ChatCustomerRepair $repair): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $sum = ['moved' => 0, 'person' => 0, 'later' => 0];

        $failed = $this->visitActiveTenants(
            'the customer of Business chats',
            'SELECT tenant_id FROM telegram_business_connections',
            function () use ($context, $repair, $dryRun, &$sum): void {
                $chats = $repair->find();
                $profiles = array_values(array_unique(array_map(static fn (ChatToCheck $chat): string => $chat->from, $chats)));
                $this->line(sprintf(
                    'company %s: %d chat(s) to look at, on %d profile(s), of which %d keep what staff entered',
                    $context->tenantId(), count($chats), count($profiles), $repair->withStaffEntries($profiles),
                ));

                $moved = 0;
                foreach ($chats as $listed) {
                    // The list may be old by now: what is printed is what is true at this moment.
                    [$how, $chat] = $this->oneChat($repair, $listed, $dryRun);
                    if ($how === null) {
                        continue;
                    }
                    // Counted and said at once: a run that is cut off has told what it did.
                    $sum[$how]++;
                    $moved += $how === 'moved' ? 1 : 0;
                    $this->line('  chat '.$chat->chatId.': '.match ($how) {
                        'moved' => sprintf('%s with %d ticket(s) to %s', $dryRun ? 'would go' : 'went', $chat->tickets,
                            $chat->to === null ? 'a new profile' : 'profile '.$chat->to),
                        'person' => 'stays, a person has to look at it',
                        'later' => 'could not be moved now, please run the command again',
                    });
                }
                if ($moved > 0 && ! $dryRun) {
                    array_map($repair->refresh(...), $profiles);
                }
            },
        );

        $this->info(sprintf(
            '%s%d chat(s) %s to the person of the chat, %d for a person to look at, %d to try again (active companies only)',
            $dryRun ? 'dry run: ' : '', $sum['moved'], $dryRun ? 'would go' : 'went', $sum['person'], $sum['later'],
        ));
        if ($sum['person'] > 0) {
            $this->line('a chat that stays: look at both profiles first. To give it to its person by hand, merge the person\'s profile into the profile the chat is on, then unlink the person\'s Telegram account from it (Doc 08 FR-10).');
        }

        return $failed === 0 && $sum['later'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{'moved'|'person'|'later'|null, ChatToCheck} null = it stands right by now */
    private function oneChat(ChatCustomerRepair $repair, ChatToCheck $listed, bool $dryRun): array
    {
        try {
            // Again, just before: the chat before this one may have made the profile that this one goes to.
            $chat = $repair->find($listed->chatId)[0] ?? null;
            if ($chat === null) {
                return [null, $listed];
            }
            if ($dryRun) {
                return [$chat->forAPerson ? 'person' : 'moved', $chat];
            }
            $moved = $chat->forAPerson ? null : $repair->move($chat);
            if ($moved !== null) {
                return ['moved', $moved];
            }

            return [$repair->find($listed->chatId) === [] ? null : 'person', $chat];
        } catch (MergeRunning|MergeNotDone) {
            return ['later', $listed];
        } catch (PDOException $e) {
            report($e); // the database is away: the other chats, and what was done, are still told

            return ['later', $listed];
        }
    }
}
