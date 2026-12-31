<?php

declare(strict_types=1);

namespace App\Domain\Customers\Privacy;

use App\Domain\Privacy\SubjectExport\Subject;
use App\Domain\Privacy\SubjectExport\SubjectCollector;
use Illuminate\Support\Facades\DB;

/** Name, accounts, contact details, the company's own fields, and where each came from. */
final class CollectProfile implements SubjectCollector
{
    public function section(): string
    {
        return 'profile';
    }

    public function file(): string
    {
        return 'profile.json';
    }

    public function columns(): array
    {
        return ['field', 'value', 'source', 'since'];
    }

    public function rows(Subject $subject): iterable
    {
        /** @var iterable<object{display_name: string|null, username: string|null, phone: string|null, language: string|null, language_source: string|null, country: string|null, country_source: string|null, blocked: bool, created_source: string, since: string|null}> $rows */
        $rows = DB::table('customers')->whereIn('id', $subject->customers)->orderByRaw('id <> ?', [$subject->customerId])->get(['display_name', 'username', 'phone', 'language', 'language_source', 'country', 'country_source', 'blocked', 'created_source', DB::raw('created_at::text AS since')]);
        foreach ($rows as $row) {
            foreach (['display_name' => null, 'username' => null, 'phone' => null, 'language' => 'language_source', 'country' => 'country_source'] as $field => $source) {
                $value = $row->{$field};
                if ($value !== null) {
                    yield ['field' => $field, 'value' => $value, 'source' => $source === null ? $row->created_source : $row->{$source}, 'since' => $row->since];
                }
            }
            // That they are blocked, yes. The labels and the reason are words of the staff for each
            // other, like the notes, and can tell of a responsible-gaming case.
            if ($row->blocked) {
                yield ['field' => 'blocked', 'value' => (string) __('privacy.package.yes'), 'source' => 'staff', 'since' => null];
            }
        }
        /** @var iterable<object{type: string, value: string, source: string, metadata: string, since: string|null}> $rows */
        $rows = DB::table('customer_identities')->whereIn('customer_id', $subject->customers)->orderBy('created_at')->get(['type', 'value', 'source', 'metadata', DB::raw('coalesce(first_seen_at, created_at)::text AS since')]);
        foreach ($rows as $row) {
            yield ['field' => 'account_'.$row->type, 'value' => $row->value, 'source' => $row->source, 'since' => $row->since];
            $metadata = json_decode($row->metadata, true);
            foreach (is_array($metadata) ? $metadata : [] as $name => $value) {
                if ($value !== null && $value !== []) {
                    yield ['field' => 'account_'.$row->type.'_'.$name, 'value' => is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE), 'source' => $row->source, 'since' => $row->since];
                }
            }
        }
        /** @var iterable<object{field_key: string, value: string, since: string|null}> $rows */
        $rows = DB::table('customer_field_values')->whereIn('customer_id', $subject->customers)->whereNotNull('value')->orderBy('field_key')->get(['field_key', 'value', DB::raw('updated_at::text AS since')]);
        foreach ($rows as $row) {
            yield ['field' => $row->field_key, 'value' => $row->value, 'source' => 'staff', 'since' => $row->since];
        }
        // Only for a holder of customers.rg_flag.view; for anybody else there is no line and no gap to see.
        /** @var iterable<object{action: string, source: string, reason: string, since: string}> $rows */
        $rows = $subject->rg ? DB::table('rg_flag_history')->whereIn('customer_id', $subject->customers)->orderBy('created_at')->get(['action', 'source', 'reason', DB::raw('created_at::text AS since')]) : [];
        foreach ($rows as $row) {
            yield ['field' => 'responsible_gaming_'.$row->action, 'value' => $row->reason, 'source' => $row->source, 'since' => $row->since];
        }
    }
}
