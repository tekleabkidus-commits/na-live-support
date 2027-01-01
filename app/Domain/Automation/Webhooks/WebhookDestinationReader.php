<?php

declare(strict_types=1);

namespace App\Domain\Automation\Webhooks;

use App\Support\Egress\EgressGuard;
use App\Support\Http\CursorPagination;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Support\Facades\DB;

/**
 * Doc 12 SEC-02 / EC-13 — what the webhook destinations screen reads. Never a secret and never its reference, only
 * whether there is one. The log shows what became of a delivery, not its payload: that names a ticket, and who may
 * see a ticket is the question of the ticket's own doors (Doc 03 FR-03).
 */
final class WebhookDestinationReader
{
    public function __construct(private readonly EgressGuard $egress) {}

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $rules = $this->rulesByDestination();
        $out = [];
        /** @var list<object{id: string, name: string, url: string, active: bool, auto_disabled_at: ?string, failure_streak: int, last_error: ?string, last_failed_at: ?string, last_delivered_at: ?string, secret_ref: ?string, secret_rotated_at: ?string, old_secret_until: ?string, created_at: string}> $rows */
        $rows = DB::select(
            'SELECT id, name, url, active, auto_disabled_at, failure_streak, last_error, last_failed_at, last_delivered_at, secret_ref, secret_rotated_at, created_at,
                    CASE WHEN secret_rotated_at + make_interval(hours => ?) > clock_timestamp() THEN secret_rotated_at + make_interval(hours => ?) END AS old_secret_until
             FROM automation_webhook_destinations WHERE deleted_at IS NULL ORDER BY lower(name), id',
            [WebhookSecrets::OVERLAP_HOURS, WebhookSecrets::OVERLAP_HOURS],
        );
        foreach ($rows as $row) {
            $out[] = [
                'id' => $row->id, 'name' => $row->name, 'url' => $row->url,
                'state' => $row->auto_disabled_at !== null ? 'auto_disabled' : ($row->active ? 'active' : 'paused'),
                'failure_streak' => $row->failure_streak,
                'last_error' => WebhookFailure::known($row->last_error), 'last_failed_at' => $row->last_failed_at, 'last_delivered_at' => $row->last_delivered_at,
                'own_secret' => $row->secret_ref !== null, 'secret_rotated_at' => $row->secret_rotated_at, 'old_secret_until' => $row->old_secret_until,
                'allowed_out' => $this->allowedOut($row->url),
                'rules' => $rules[$row->id] ?? [], 'created_at' => $row->created_at,
            ];
        }

        return $out;
    }

    /** @return array{data: list<array<string, mixed>>, next_cursor: string|null} the newest first */
    public function deliveries(string $destinationId, CursorPagination $paging, ?string $state): array
    {
        $query = DB::table('automation_webhook_deliveries')->where('destination_id', $destinationId)
            ->when($state !== null, static fn ($q) => $q->where('state', $state))
            ->select(['id', 'event_name', 'rule_id', 'execution_id', 'state', 'attempts', 'last_status_code', 'last_error', 'next_attempt_at', 'delivered_at', 'created_at', 'updated_at']);
        $page = $paging->paginateNewestFirst($query);
        $names = DB::table('automation_rules')->whereIn('id', $page->items->pluck('rule_id')->filter()->unique()->all())->pluck('name', 'id');
        $kept = DB::table('automation_rule_executions')->whereIn('id', $page->items->pluck('execution_id')->filter()->unique()->all())->pluck('id')->flip();
        $data = [];
        /** @var object{id: string, event_name: string, rule_id: ?string, execution_id: ?string, state: string, attempts: int, last_status_code: ?int, last_error: ?string, next_attempt_at: ?string, delivered_at: ?string, created_at: string, updated_at: string} $row */
        foreach ($page->items as $row) {
            $data[] = [
                'id' => $row->id, 'test' => $row->event_name === WebhookDeliveries::TEST_EVENT,
                'rule_id' => $row->rule_id, 'rule_name' => $row->rule_id === null ? null : ($names[$row->rule_id] ?? null),
                // The run is pruned after 90 days; without it there is no page to open.
                'execution_id' => $row->execution_id !== null && isset($kept[$row->execution_id]) ? $row->execution_id : null,
                'state' => $row->state, 'attempts' => $row->attempts, 'status_code' => $row->last_status_code, 'error' => WebhookFailure::known($row->last_error),
                'next_attempt_at' => $row->next_attempt_at, 'created_at' => $row->created_at,
                'ended_at' => $row->state === 'queued' ? null : ($row->delivered_at ?? $row->updated_at),
            ];
        }

        return ['data' => $data, 'next_cursor' => $page->nextCursor];
    }

    /**
     * Is this host on the platform's own list (ADR 0030)? Null where the egress proxy decides: the app cannot ask
     * it, a test shows it.
     */
    private function allowedOut(string $url): ?bool
    {
        return $this->egress->enforced() ? $this->egress->refusal(new Uri($url)) === null : null;
    }

    /**
     * The rules that name a destination, in the revision that runs or in the newest draft.
     *
     * @return array<string, list<array{id: string, name: string, active: bool}>>
     */
    private function rulesByDestination(): array
    {
        /** @var list<object{destination_id: string, id: string, name: string, active: bool}> $rows */
        $rows = DB::select(<<<'SQL'
            SELECT DISTINCT a.card->>'destination_id' AS destination_id, r.id, r.name, r.active, r.position
            FROM automation_rules r
            JOIN automation_rule_revisions v ON v.rule_id = r.id AND (v.id = r.active_revision_id OR v.id = (
                SELECT n.id FROM automation_rule_revisions n WHERE n.rule_id = r.id ORDER BY n.created_at DESC, n.id DESC LIMIT 1))
            CROSS JOIN LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(v.definition->'actions') = 'array' THEN v.definition->'actions' ELSE '[]'::jsonb END) AS a(card)
            WHERE a.card->>'type' = 'webhook_out' AND a.card->>'destination_id' <> ''
            ORDER BY r.position, r.id
        SQL);
        $out = [];
        foreach ($rows as $row) {
            $out[$row->destination_id][] = ['id' => $row->id, 'name' => $row->name, 'active' => $row->active];
        }

        return $out;
    }
}
