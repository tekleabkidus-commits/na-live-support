<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use App\Models\Message;
use Carbon\CarbonImmutable;

/** Sends replies with a file beside the lane worker, so that the other chats do not wait for the upload (Doc 04 NFR-02). */
interface FileSends
{
    /** Is there room for one more? */
    public function free(): bool;

    /**
     * The row says `sending`. True: somebody else runs LaneWorker::finishSend() for it now. False: nobody does.
     *
     * @param  CarbonImmutable|null  $before  the time of the next try, when it is tried before that
     */
    public function start(Message $message, CarbonImmutable $now, ?CarbonImmutable $before): bool;
}
