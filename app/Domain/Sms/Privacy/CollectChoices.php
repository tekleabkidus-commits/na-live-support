<?php

declare(strict_types=1);

namespace App\Domain\Sms\Privacy;

use App\Domain\Privacy\SubjectExport\Subject;
use App\Domain\Privacy\SubjectExport\SubjectCollector;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** What the customer said yes and no to: opt-outs, and marketing that was stopped. */
final class CollectChoices implements SubjectCollector
{
    public function section(): string
    {
        return 'choices';
    }

    public function file(): string
    {
        return 'choices.json';
    }

    public function columns(): array
    {
        return ['at', 'choice', 'to', 'source', 'ended_at'];
    }

    public function rows(Subject $subject): iterable
    {
        $phones = DB::table('customer_identities')->whereIn('customer_id', $subject->customers)->where('type', 'phone')->pluck('value')
            ->merge(DB::table('customers')->whereIn('id', $subject->customers)->whereNotNull('phone')->pluck('phone'))->unique()->all();
        /** @var iterable<object{phone: string, source: string, at: string, ended_at: string|null}> $rows */
        $rows = DB::table('sms_optouts')->whereIn('phone', $phones)->orderBy('created_at')->get(['phone', 'source', DB::raw('created_at::text AS at'), DB::raw('restored_at::text AS ended_at')]);
        foreach ($rows as $row) {
            yield ['at' => $row->at, 'choice' => 'sms_opt_out', 'to' => $row->phone, 'source' => $row->source, 'ended_at' => $row->ended_at];
        }
        // A stop that comes from the responsible-gaming flag would give the flag away.
        /** @var iterable<object{source: string, at: string, ended_at: string|null}> $rows */
        $rows = DB::table('customer_marketing_suppressions')->whereIn('customer_id', $subject->customers)->when(! $subject->rg, static fn (Builder $q): Builder => $q->whereRaw("reason !~* '\m(rg|responsible)'"))
            ->orderBy('created_at')->get(['source', DB::raw('created_at::text AS at'), DB::raw('cleared_at::text AS ended_at')]);
        foreach ($rows as $row) {
            yield ['at' => $row->at, 'choice' => 'no_marketing', 'to' => null, 'source' => $row->source, 'ended_at' => $row->ended_at];
        }
    }
}
