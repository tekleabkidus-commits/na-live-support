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

        return [
            new TableStep('ticket_summaries', 'ai_ticket_summaries', $ticket),
            new TableStep('ticket_summaries', 'ticket_handoff_packets', $ticket),
            new TableStep('ticket_texts', 'ticket_merge_snapshots', $scope->tickets('x.source_ticket_id').' OR '.$scope->tickets('x.target_ticket_id')),
            new TableStep('ticket_texts', 'tickets', "{$scope->tickets('x.id')} AND (x.subject IS NOT NULL OR x.form_data IS NOT NULL OR jsonb_exists(x.escalation, 'reason'))",
                "subject = NULL, subject_source = NULL, form_data = NULL, escalation = y.escalation - 'reason'"),
            $scope->full()
                ? new TableStep('ticket_texts', 'ticket_list_items', "{$ticket} AND (x.subject IS NOT NULL OR x.snippet IS NOT NULL OR x.customer_display_name IS DISTINCT FROM {$name})", "subject = NULL, snippet = NULL, customer_display_name = {$name}", 'ticket_id')
                : new TableStep('ticket_texts', 'ticket_list_items', "{$ticket} AND (x.subject IS NOT NULL OR x.snippet IS NOT NULL)", 'subject = NULL, snippet = NULL', 'ticket_id'),
        ];
    }
}
