<?php

declare(strict_types=1);

namespace App\Http\Controllers\Telegram;

use App\Domain\Telegram\Connections\ConnectionLifecycle;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * FR-07 step 3 (SEC-04) / EC-01: the admin confirms a connection is really
 * the operator's account, or rejects a wrong one. Permission
 * telegram.connections.manage; B6-S02's server side. The confirm step is the
 * security control — an unconfirmed connection never routes until this action
 * runs — so the answer is always what really happened, never a blind "ok".
 */
final class ConnectionAdminController
{
    public function __construct(
        private readonly ConnectionLifecycle $lifecycle,
        private readonly AuditLogger $audit,
    ) {}

    public function confirm(Request $request, string $connectionId): JsonResponse
    {
        $account = $this->account($connectionId);

        $outcome = DB::transaction(function () use ($request, $connectionId, $account): string {
            $outcome = $this->lifecycle->confirm($connectionId, $this->actorId($request));
            if ($outcome === 'confirmed') {
                $this->record($request, 'telegram.connection_confirmed', $account);
            }

            return $outcome;
        });

        if ($outcome === 'already_active') {
            // EC-02: the second admin joins the same confirm; nothing changed, nothing to audit.
            $request->attributes->set('audit.noop', true);
        } elseif ($outcome !== 'confirmed') {
            return $this->notWaiting();
        }

        return new JsonResponse(['confirmed' => true]);
    }

    public function reject(Request $request, string $connectionId): JsonResponse
    {
        $account = $this->account($connectionId);

        $rejected = DB::transaction(function () use ($request, $connectionId, $account): bool {
            if (! $this->lifecycle->reject($connectionId)) {
                return false;
            }
            $this->record($request, 'telegram.connection_rejected', $account);

            return true;
        });

        return $rejected ? new JsonResponse(['rejected' => true]) : $this->notWaiting();
    }

    /** C-10: read before acting, because a reject deletes the row the audit has to name. */
    private function account(string $connectionId): object
    {
        $row = DB::table('telegram_business_connections')->where('connection_id', $connectionId)
            ->first(['id', 'connection_id', 'account_user_id', 'account_name', 'account_username']);
        abort_if($row === null, 404);

        return $row;
    }

    private function record(Request $request, string $action, object $account): void
    {
        $fields = (array) $account;

        $this->audit->record(
            actionKey: $action,
            entity: 'telegram_business_connection',
            entityId: is_string($fields['id']) ? $fields['id'] : null,
            actorType: AuditActor::Staff,
            payload: [
                'route' => $request->route()?->getName(),
                'connection_id' => $fields['connection_id'],
                'account_user_id' => $fields['account_user_id'],
                'account_name' => $fields['account_name'],
                'account_username' => $fields['account_username'],
            ],
            actorId: $this->actorId($request),
        );
    }

    private function actorId(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();
        abort_unless(is_string($id), 401);

        return $id;
    }

    private function notWaiting(): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __('telegram.error.not_waiting'));
    }
}
