<?php

declare(strict_types=1);

namespace App\Domain\Sms\Privacy;

use App\Domain\Privacy\SubjectExport\Subject;
use App\Domain\Privacy\SubjectExport\SubjectCollector;
use Illuminate\Support\Facades\DB;

final class CollectSms implements SubjectCollector
{
    public function section(): string
    {
        return 'sms';
    }

    public function file(): string
    {
        return 'sms.json';
    }

    public function columns(): array
    {
        return ['at', 'to', 'text', 'status'];
    }

    public function rows(Subject $subject): iterable
    {
        /** @var iterable<object{at: string, phone: string, rendered_body: string|null, state: string}> $rows */
        $rows = DB::table('sms_messages')->whereIn('customer_id', $subject->customers)->where('is_test', false)->orderBy('queued_at')
            ->select([DB::raw('coalesce(sent_at, queued_at)::text AS at'), 'phone', 'rendered_body', 'state'])->cursor();
        foreach ($rows as $row) {
            yield ['at' => $row->at, 'to' => $row->phone, 'text' => $row->rendered_body, 'status' => $row->state];
        }
    }
}
