<?php

declare(strict_types=1);

namespace App\Http\Controllers\Audit;

use App\Domain\Audit\Reading\SealStates;
use App\Jobs\Audit\VerifyAuditDays;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Doc 17 FR-13: the seals of the days, the last checks, and a check on demand. */
final class IntegrityController
{
    private const DAYS = 31;

    public function __construct(private readonly SealStates $seals, private readonly TenantContext $context, private readonly AuditLogger $audit) {}

    public function show(Request $request): JsonResponse
    {
        /** @var array{before?: string} $input */
        $input = $request->validate(['before' => ['date_format:Y-m-d']]);
        $last = CarbonImmutable::parse($input['before'] ?? CarbonImmutable::now('UTC')->addDay()->toDateString(), 'UTC')->subDay();
        $first = DB::scalar("SELECT least((SELECT min(day) FROM audit_day_seals), (SELECT (created_at AT TIME ZONE 'UTC')::date FROM tenants WHERE id = ?))::text", [$this->context->tenantId()]);
        $days = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $day = $last->subDays($i)->toDateString();
            if (is_string($first) && $day < $first) {
                break;
            }
            $days[] = $day;
        }

        return new JsonResponse([
            'days' => array_values($this->seals->of($days)),
            'next' => count($days) === self::DAYS ? end($days) : null,
            'checks' => DB::select("SELECT id, trigger, status, day_from::text, day_to::text, days_checked, entries_checked, break_day::text, break_position, break_kind, to_char(checked_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS checked_at FROM audit_verifications ORDER BY checked_at DESC LIMIT 10"),
            'anchor' => [
                'driver' => config('audit.anchor.driver'),
                'waiting' => DB::table('audit_anchors')->where('status', 'waiting')->count(), 'last_day' => DB::table('audit_anchors')->where('status', 'anchored')->max('day'),
            ],
        ]);
    }

    /** The check reads as the platform and so runs in a job; its result appears in the list above. */
    public function verify(Request $request): JsonResponse
    {
        /** @var array{from: string, to: string} $input */
        $input = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today']]);
        abort_if(CarbonImmutable::parse($input['from'])->diffInDays(CarbonImmutable::parse($input['to'])) >= 400, 422);
        /** @var User $user */
        $user = $request->user();
        $this->audit->record('audit.verified', 'audit_verification', null, AuditActor::Staff, ['day_from' => $input['from'], 'day_to' => $input['to'], 'status' => 'requested'], actorId: $user->identifier());
        VerifyAuditDays::dispatch($this->context->tenantId(), $input['from'], $input['to']);

        return new JsonResponse(['started' => true], 202);
    }
}
