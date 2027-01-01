<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Privacy;

use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TableErasure;
use App\Domain\Privacy\Erasure\TableStep;

/**
 * What was written into a ticket. The ticket itself stays as an empty shell: number, dates,
 * status, priority, department and tags, which say how the team worked and nothing about the
 * person (decision D-10).
 */
final class EraseTicketText extends TableErasure
{
    public function stage(): string
    {
        return 'tickets';
    }

    protected function steps(ErasureScope $scope): array
    {
        $ticket = $scope->tickets('x.ticket_id');
        $name = $scope->text($scope->plan['label']);
        // Tags are free text. One that also stands on somebody else's ticket is a category and stays for
        // the statistics; one that only this customer's tickets have can be about the person.
        $shared = static fn (string $tag): string => "EXISTS (SELECT 1 FROM tickets o WHERE {$scope->tenant('o')} AND o.tags @> ARRAY[{$tag}]::text[] AND NOT {$scope->tickets('o.id')})";

        // The reason or note that staff wrote for a batch of tickets, and its tags by the same rule.
        $batch = "x.id IN (SELECT i.bulk_job_id FROM ticket_bulk_job_items i WHERE {$scope->tenant('i')} AND {$scope->tickets('i.ticket_id')})";
        $batchTags = "jsonb_array_elements_text(CASE WHEN jsonb_typeof(x.params->'tags') = 'array' THEN x.params->'tags' ELSE '[]' END)";

        return [
            new TableStep('ticket_summaries', 'ai_ticket_summaries', $ticket),
            new TableStep('ticket_summaries', 'ticket_handoff_packets', $ticket),
            new TableStep('ticket_texts', 'ticket_merge_snapshots', $scope->tickets('x.source_ticket_id').' OR '.$scope->tickets('x.target_ticket_id')),
            new TableStep('ticket_texts', 'tickets', "{$scope->tickets('x.id')} AND (x.subject IS NOT NULL OR x.form_data IS NOT NULL OR jsonb_exists(x.escalation, 'reason'))",
                "subject = NULL, subject_source = NULL, form_data = NULL, escalation = y.escalation - 'reason'"),
            new TableStep('ticket_tags', 'tickets', "{$scope->tickets('x.id')} AND EXISTS (SELECT 1 FROM unnest(x.tags) g WHERE NOT {$shared('g')})", "tags = ARRAY(SELECT g FROM unnest(y.tags) g WHERE {$shared('g')})"),
            new TableStep('ticket_tags', 'ticket_list_items', "{$ticket} AND EXISTS (SELECT 1 FROM jsonb_array_elements_text(x.tags) g WHERE NOT {$shared('g')})",
                "tags = (SELECT coalesce(jsonb_agg(g), '[]') FROM jsonb_array_elements_text(y.tags) g WHERE {$shared('g')})", 'ticket_id'),
            new TableStep('ticket_texts', 'ticket_bulk_jobs', "{$batch} AND (jsonb_exists(x.params, 'reason') OR jsonb_exists(x.params, 'note') OR EXISTS (SELECT 1 FROM {$batchTags} g WHERE NOT {$shared('g')}))", "params = y.params - 'reason' - 'note' - 'tags'"),
            $scope->full()
                ? new TableStep('ticket_texts', 'ticket_list_items', "{$ticket} AND (x.subject IS NOT NULL OR x.snippet IS NOT NULL OR x.customer_display_name IS DISTINCT FROM {$name})", "subject = NULL, snippet = NULL, customer_display_name = {$name}", 'ticket_id')
                : new TableStep('ticket_texts', 'ticket_list_items', "{$ticket} AND (x.subject IS NOT NULL OR x.snippet IS NOT NULL)", 'subject = NULL, snippet = NULL', 'ticket_id'),
        ];
    }
}
