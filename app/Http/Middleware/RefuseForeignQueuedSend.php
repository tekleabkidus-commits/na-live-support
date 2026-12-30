<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Doc 07 SEC-03 (owner ruling 2026-12-29): a waiting send says who put it into the
 * browser's waiting list (`queued_by`, a user id). When that is not the signed-in
 * person — another person signed in on the same browser — the send is refused here,
 * FIRST: before the permission check, before the conversation is looked up, before
 * anything is read or written. Nothing leaves under the wrong name, and the answer
 * is the same whatever the second person may or may not do or see.
 *
 * Why before the permission check: a second person WITHOUT the right to reply would
 * otherwise be answered "forbidden", and the page would report the first person's
 * reply as refused for good — it was only stopped because someone else was signed in.
 *
 * `queued_by` is only ever COMPARED with the session's user. It selects no data, it is
 * never an author, and it is never a tenant (N-02). A request without it is untouched.
 */
final class RefuseForeignQueuedSend
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $queuedBy = $request->input('queued_by');
        $user = $request->user();

        if (is_string($queuedBy) && $queuedBy !== '' && $user instanceof User && $queuedBy !== $user->identifier()) {
            return ProblemDetails::response(
                ErrorCode::QueuedSendOwnerMismatch,
                409,
                (string) __(ErrorCode::QueuedSendOwnerMismatch->titleI18nKey()),
            );
        }

        return $next($request);
    }
}
