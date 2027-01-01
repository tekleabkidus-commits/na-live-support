<?php

declare(strict_types=1);

namespace App\Domain\Csat\Privacy;

use App\Domain\Privacy\SubjectExport\Subject;
use App\Domain\Privacy\SubjectExport\SubjectCollector;
use Illuminate\Support\Facades\DB;

final class CollectRatings implements SubjectCollector
{
    public function section(): string
    {
        return 'ratings';
    }

    public function file(): string
    {
        return 'ratings.json';
    }

    public function columns(): array
    {
        return ['at', 'number', 'score', 'comment'];
    }

    public function rows(Subject $subject): iterable
    {
        /** @var iterable<object{at: string, number: int|null, score: int, comment: string|null}> $rows */
        $rows = DB::table('survey_responses AS r')->join('surveys AS s', 's.id', '=', 'r.survey_id')->leftJoin('tickets AS t', 't.id', '=', 's.ticket_id')
            ->whereIn('s.customer_id', $subject->customers)->orderBy('r.responded_at')->get([DB::raw('r.responded_at::text AS at'), 't.number', 'r.score', 'r.comment']);
        foreach ($rows as $row) {
            yield ['at' => $row->at, 'number' => $row->number, 'score' => $row->score, 'comment' => $row->comment];
        }
    }
}
