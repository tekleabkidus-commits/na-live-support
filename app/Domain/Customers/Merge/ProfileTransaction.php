<?php

declare(strict_types=1);

namespace App\Domain\Customers\Merge;

use Illuminate\Database\DetectsLostConnections;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * The one database transaction of a merge, of its undo and of an unlink (ADR 0044): the same limits, three tries
 * after a deadlock, and a look at what is saved when the answer to the COMMIT is lost.
 *
 * THE ORDER OF THE LOCKS: the profiles (by id), then the chats, then the tickets, and THEN what the work reads and
 * checks. InboundPersister and the responsible-gambling override lock the profile before the chat too. FOR NO KEY
 * UPDATE everywhere: a new ticket or message looks at the profile or the chat through its foreign key, and the
 * stronger FOR UPDATE would make the two wait for each other.
 */
final class ProfileTransaction
{
    use DetectsLostConnections;

    /** A deadlock (40P01) is tried again; three times in all. */
    private const TRIES = 3;

    /**
     * A chat of these people never waits longer than this. 5 s is not to be raised without a look at SyncReader:
     * the inbox catch-up leaves 10 s for events that are saved late.
     */
    private const LIMITS = ['lock_timeout' => '2s', 'statement_timeout' => '5s', 'transaction_timeout' => '5s'];

    /**
     * @template T
     *
     * @param  non-empty-list<string>  $profiles  locked by id
     * @param  string  $chatsOf  the profile whose chats and tickets are moved
     * @param  callable(): T  $work
     * @param  callable(T): bool  $isSaved  asked of the rows when nobody told us how the COMMIT ended
     * @return T
     */
    public function run(array $profiles, string $chatsOf, callable $work, callable $isSaved): mixed
    {
        /** @var array{}|array{T} $result the work's answer: it came as far as the COMMIT */
        $result = [];

        try {
            DB::transaction(function () use ($profiles, $chatsOf, $work, &$result): void {
                $result = [];
                $this->lock($profiles, $chatsOf);
                $result = [$work()];
            }, self::TRIES);
        } catch (PDOException $e) {
            // Before the COMMIT nothing is saved. The answer to the COMMIT itself can be lost although it is
            // saved: then the rows tell.
            if ($result === [] || ! $this->saved($profiles, static fn (): bool => $isSaved($result[0]), $e)) {
                throw $this->canPass($e) ? new MergeNotDone($e) : $e;
            }
        }
        assert($result !== []);

        return $result[0];
    }

    /** @param  non-empty-list<string>  $profiles */
    private function lock(array $profiles, string $chatsOf): void
    {
        $this->limit();
        DB::table('customers')->whereIn('id', $profiles)->orderBy('id')->lock('for no key update')->pluck('id');
        DB::table('conversations')->where('customer_id', $chatsOf)->orderBy('id')->lock('for no key update')->pluck('id');
        // Some acts change a ticket first and then its chat. Then this one gives way: it waits for a ticket
        // less than the second after which PostgreSQL looks for a deadlock and ends one of the two.
        if (DB::transactionLevel() === 1) {
            DB::statement("SET LOCAL lock_timeout = '500ms'");
        }
        DB::table('tickets')->where('customer_id', $chatsOf)->orderBy('id')->lock('for no key update')->pluck('id');
    }

    /** SET LOCAL ends with the transaction. Inside a caller's transaction nothing is set: it is not ours to end. */
    private function limit(): void
    {
        if (DB::transactionLevel() > 1) {
            return;
        }
        foreach (self::LIMITS as $name => $limit) {
            DB::statement("SET LOCAL {$name} = '{$limit}'");
        }
    }

    /** An error that another try can cure (a lock, a limit, a deadlock, a restart, a lost connection), not one of the data. */
    private function canPass(PDOException $e): bool
    {
        $state = (string) $e->getCode();

        return $state === '25P04' || in_array(substr($state, 0, 2), ['08', '40', '53', '55', '57'], true)
            || $this->causedByLostConnection($e);
    }

    /**
     * When the database cannot be asked, nobody knows, and the first error goes on as it is.
     *
     * @param  non-empty-list<string>  $profiles
     * @param  callable(): bool  $isSaved
     */
    private function saved(array $profiles, callable $isSaved, PDOException $error): bool
    {
        try {
            // A plain query first: on a dead connection it makes Laravel connect again, a BEGIN cannot.
            DB::select('SELECT 1');

            return DB::transaction(function () use ($profiles, $isSaved): bool {
                // The lost session may still be saving: this waits until it has let go of the profiles.
                $this->limit();
                DB::table('customers')->whereIn('id', $profiles)->orderBy('id')->lock('for share')->pluck('id');

                return $isSaved();
            }, self::TRIES);
        } catch (PDOException) {
            throw $error;
        }
    }
}
