<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Privacy;

use App\Domain\Privacy\SubjectExport\Subject;
use App\Domain\Privacy\SubjectExport\SubjectCollector;
use Illuminate\Support\Facades\DB;

final class CollectTickets implements SubjectCollector
{
    public function section(): string
    {
        return 'tickets';
    }

    public function file(): string
    {
        return 'tickets.json';
    }

    public function columns(): array
    {
        return ['number', 'subject', 'status', 'created_at', 'closed_at'];
    }

    public function rows(Subject $subject): iterable
    {
        /** @var iterable<object{number: int, subject: string|null, status: string, created_at: string, closed_at: string|null, resolved_at: string|null, form_data: string|null}> $rows */
        $rows = DB::table('tickets')->whereIn('customer_id', $subject->customers)->orderBy('number')
            ->cursor();
        foreach ($rows as $ticket) {
            yield [
                'number' => $ticket->number, 'subject' => $ticket->subject, 'status' => $ticket->status, 'created_at' => $ticket->created_at,
                'closed_at' => $ticket->closed_at ?? $ticket->resolved_at, 'form' => $ticket->form_data,
            ];
        }
    }
}
