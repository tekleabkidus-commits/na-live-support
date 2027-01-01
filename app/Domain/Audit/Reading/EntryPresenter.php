<?php

declare(strict_types=1);

namespace App\Domain\Audit\Reading;

use App\Domain\Audit\Masking\PayloadMasker;
use App\Domain\Audit\Registry\AuditMatrix;
use App\Domain\Audit\Registry\ObjectLabels;
use App\Domain\Audit\Registry\PayloadDiff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One shape for an entry, wherever it is shown (Doc 17 FR-07 "one source, many windows").
 *
 * ERASED PEOPLE. An entry cannot be changed, so what it says about a customer whose data was
 * erased is masked here, on every screen and in every export (BR-07, FR-15).
 *
 * @phpstan-import-type Row from EntryQuery
 *
 * @phpstan-type Change array{field: string, old: string|null, new: string|null, had_old: bool, has_new: bool, kept: int|null, masked: bool}
 * @phpstan-type Entry array{id: string, at: string, action: string, phrase: string, module: string, high: bool, actor: array{type: string, id: string|null, label: string|null}, behalf: array{type: string, id: string|null, label: string|null}|null, object: array{type: string, id: string|null, label: string|null, name: string|null, href: string|null}, related: list<array{type: string, id: string, label: string|null, href: string|null}>, changes: list<Change>, details: list<array{field: string, value: string}>, reason: string|null, ip: string|null, user_agent: string|null, trace: string|null, corrects: string|null, flawed: bool}
 */
final class EntryPresenter
{
    /** Fields of a payload that hold a person's own words or data. */
    private const PERSONAL = ['subject', 'display_name', 'username', 'phone', 'email', 'value', 'name', 'language', 'country', 'tags', 'note', 'comment', 'answer'];

    /** Fields of an entry about a profile that say what was done and nothing about the person. */
    private const HARMLESS = ['type', 'source', 'moved_conversations', 'moved_tickets', 'reference', 'scope'];

    /**
     * @param  list<Row>  $rows
     * @return list<Entry>
     */
    public function present(array $rows, Reader $reader): array
    {
        $ids = [];
        foreach ($rows as $row) {
            foreach ([['type' => $row->entity, 'id' => $row->entity_id], ...self::list($row->secondary_objects)] as $object) {
                if (is_string($object['id'] ?? null)) {
                    $ids[$object['type']][$object['id']] = $object['id'];
                }
            }
        }
        $names = ObjectLabels::names(array_map(array_values(...), $ids));
        $customers = $this->customers($ids);

        return array_map(fn (object $row): array => $this->entry($row, $reader, $names, $customers), $rows);
    }

    /**
     * @param  Row  $row
     * @param  array<string, string>  $names
     * @param  array{names: array<string, string|null>, erased: array<string, true>}  $customers
     * @return Entry
     */
    private function entry(object $row, Reader $reader, array $names, array $customers): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode($row->payload, true) ?: [];
        if (! $reader->rg) {
            $payload = self::withoutGaming($payload, $reader);
        }
        $diff = ['old' => self::map($row->old), 'new' => self::map($row->new)];
        if ($diff['old'] === [] && $diff['new'] === []) {
            $derived = PayloadDiff::of($payload);        // an entry from before Doc 17
            $diff = ['old' => $derived['old'] ?? [], 'new' => $derived['new'] ?? []];
        }

        $related = self::list($row->secondary_objects);
        $erased = isset($customers['erased'][$row->entity_id ?? '']);
        foreach ($related as $object) {
            $erased = $erased || isset($customers['erased'][$object['id']]);
        }
        $secret = $erased ? [...self::PERSONAL, ...AuditMatrix::identityFields($row->action_key)] : [];
        // A company names its own profile fields, so in an entry about the profile nothing is known to be harmless but this.
        $ownFields = $erased && AuditMatrix::module($row->action_key) === 'customer';
        $show = static function (string $field, mixed $value) use ($secret, $names, $ownFields): ?string {
            if ($value === null) {
                return null;
            }
            $text = match (true) {
                is_string($value) => $names[$value] ?? $value,
                self::isPlainList($value) => implode(', ', array_map(static fn (string $v): string => $names[$v] ?? $v, $value)),
                default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            };

            $harmless = is_bool($value) || is_string($value) && Str::isUuid($value) || in_array($field, self::HARMLESS, true);

            return $text !== '' && (in_array(Str::afterLast($field, '.'), $secret, true) || $ownFields && ! $harmless) ? PayloadMasker::MASK : $text;
        };

        $changes = [];
        foreach (array_keys($diff['old'] + $diff['new']) as $field) {
            // Of a list (a role's permissions) only what went and what came is worth reading.
            [$was, $is] = [$diff['old'][$field] ?? null, $diff['new'][$field] ?? null];
            $kept = null;
            if (self::isPlainList($was) && self::isPlainList($is)) {
                $kept = count(array_intersect($was, $is));
                $diff['old'][$field] = array_values(array_diff($was, $is));
                $diff['new'][$field] = array_values(array_diff($is, $was));
            }
            $old = $show((string) $field, $diff['old'][$field] ?? null);
            $new = $show((string) $field, $diff['new'][$field] ?? null);
            $changes[] = [
                'field' => (string) $field, 'old' => $old, 'new' => $new,
                'had_old' => array_key_exists($field, $diff['old']), 'has_new' => array_key_exists($field, $diff['new']), 'kept' => $kept,
                'masked' => str_contains(($old ?? '').($new ?? ''), PayloadMasker::MASK),
            ];
        }

        $details = [];
        foreach ($payload as $field => $value) {
            $isChange = in_array($field, ['old', 'new', 'reason'], true) || preg_match('/^(old|new|from|to|previous)_/', $field) === 1;
            if (! $isChange && $value !== null && $value !== '' && $value !== []) {
                $details[] = ['field' => $field, 'value' => (string) $show($field, $value)];
            }
        }

        $reason = $row->reason ?? (is_string($payload['reason'] ?? null) ? $payload['reason'] : null);
        $phrase = __('audit_actions')[$row->action_key] ?? null;

        return [
            'id' => $row->id, 'at' => $row->occurred_at, 'action' => $row->action_key,
            'phrase' => is_string($phrase) ? $phrase : $row->action_key,
            'module' => AuditMatrix::module($row->action_key), 'high' => $row->visibility === AuditMatrix::HIGH,
            'actor' => ['type' => $row->actor_type, 'id' => $row->actor_id, 'label' => $row->actor_type === 'customer' ? null : $row->actor_label],
            'behalf' => $row->on_behalf_of_type === null ? null : ['type' => $row->on_behalf_of_type, 'id' => $row->on_behalf_of_id, 'label' => $row->on_behalf_of_label],
            'object' => [
                'type' => $row->entity, 'id' => $row->entity_id, 'label' => $row->object_label,
                'name' => $row->entity === 'customer' && $reader->names ? $customers['names'][$row->entity_id ?? ''] ?? null : null,
                'href' => self::href($row->entity, $row->entity_id),
            ],
            'related' => array_map(static fn (array $o): array => ['type' => $o['type'], 'id' => $o['id'], 'label' => $o['type'] === 'customer' ? ($reader->names ? $customers['names'][$o['id']] ?? null : null) : ($names[$o['id']] ?? null), 'href' => self::href($o['type'], $o['id'])], $related),
            'changes' => $changes, 'details' => $details,
            'reason' => $reason !== null && $erased ? PayloadMasker::MASK : $reason,
            'ip' => $row->ip, 'user_agent' => $row->user_agent, 'trace' => $row->correlation_id, 'corrects' => $row->corrects, 'flawed' => $row->schema_violation,
        ];
    }

    /**
     * The customers behind these objects: their live name, and which of them were erased. A ticket
     * and a conversation count for their customer.
     *
     * @param  array<string, array<string, string>>  $ids
     * @return array{names: array<string, string|null>, erased: array<string, true>}
     */
    private function customers(array $ids): array
    {
        $names = [];
        $erased = [];
        foreach (['customer' => 'SELECT c.id, c.id AS object, c.display_name, c.erased_at FROM customers c WHERE c.id IN (%s)',
            'ticket' => 'SELECT c.id, t.id AS object, c.display_name, c.erased_at FROM tickets t JOIN customers c ON c.id = t.customer_id WHERE c.erased_at IS NOT NULL AND t.id IN (%s)',
            'conversation' => 'SELECT c.id, v.id AS object, c.display_name, c.erased_at FROM conversations v JOIN customers c ON c.id = v.customer_id WHERE c.erased_at IS NOT NULL AND v.id IN (%s)'] as $type => $sql) {
            $list = array_values($ids[$type] ?? []);
            if ($list === []) {
                continue;
            }
            /** @var list<object{id: string, object: string, display_name: string|null, erased_at: string|null}> $rows */
            $rows = DB::select(sprintf($sql, implode(',', array_fill(0, count($list), '?'))), $list);
            foreach ($rows as $row) {
                if ($row->erased_at !== null) {
                    $erased[$row->object] = true;
                    $names[$row->id] = (string) __('audit.erased_customer');
                } else {
                    $names[$row->id] = $row->display_name;
                }
            }
        }

        return ['names' => $names, 'erased' => $erased];
    }

    private static function href(string $type, ?string $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return match ($type) {
            'customer' => '/customers/'.$id,
            'ticket' => '/inbox?ticket='.$id,
            'role' => '/admin/roles/'.$id.'/edit',
            'user' => '/admin/users/'.$id.'/overrides',
            'widget' => '/admin/widgets/'.$id.'/edit',
            'automation_rule' => '/admin/workflow/rules/'.$id,
            'erasure_request' => '/admin/privacy/erasures/'.$id,
            'department', 'queue', 'team' => '/admin/organization',
            'kb_article_variant' => '/admin/kb/variants/'.$id.'/edit',
            default => null,
        };
    }

    /**
     * For a reader without customers.rg_flag.view. An export that somebody else made of such entries
     * is itself an entry: its filters and its number would tell what this reader may not know.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function withoutGaming(array $payload, Reader $reader): array
    {
        $payload = array_diff_key($payload, array_flip(AuditMatrix::absentFields()));
        $filters = $payload['filters'] ?? data_get($payload, 'params.filters');

        return is_array($filters) ? array_diff_key($payload, ['entry_count' => 1] + ($reader->mayKnow($filters) ? [] : ['params' => 1, 'filters' => 1])) : $payload;
    }

    /** @return list<array{type: string, id: string}> */
    private static function list(?string $json): array
    {
        /** @var list<array{type: string, id: string}> $list */
        $list = $json === null ? [] : json_decode($json, true);

        return $list;
    }

    /** @phpstan-assert-if-true list<string> $value */
    private static function isPlainList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && array_filter($value, is_string(...)) === $value;
    }

    /** @return array<string, mixed> */
    private static function map(?string $json): array
    {
        $map = $json === null ? [] : json_decode($json, true);
        /** @var array<string, mixed> $fields */
        $fields = is_array($map) ? $map : ['value' => $map];

        return $fields;
    }
}
