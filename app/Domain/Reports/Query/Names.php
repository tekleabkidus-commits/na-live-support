<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use App\Domain\Reports\Support\Cast;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * What a value of a dimension is called today. A thing that was deleted keeps its name and says that it is gone (EC-11);
 * a person's name is given to those only who may see people's figures (BR-04).
 */
final class Names
{
    /** @var array<string, array<string, array{label: string, deleted: bool}>> */
    private array $known = [];

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  list<string|null>  $ids
     * @return array<string, array{label: string, deleted: bool}> by id; '' = "none"
     */
    public function of(string $dimension, array $ids, ReportViewer $viewer, string $language): array
    {
        $out = [];
        $wanted = [];
        foreach ($ids as $id) {
            if ($id === null || $id === '') {
                $out[''] = ['label' => $this->text('none.'.$dimension) ?? $this->text('none.other') ?? '—', 'deleted' => false];
            } elseif ($dimension === 'agent' && ! $viewer->mayName($id)) {
                $out[$id] = ['label' => $this->text('hidden_agent') ?? '—', 'deleted' => false];
            } else {
                $wanted[] = $id;
            }
        }
        $cache = $dimension.'|'.$language;
        $missing = array_values(array_diff($wanted, array_map(strval(...), array_keys($this->known[$cache] ?? []))));
        if ($missing !== []) {
            $this->known[$cache] = $this->look($dimension, $missing, $language) + ($this->known[$cache] ?? []);
        }
        foreach ($wanted as $id) {
            $out[$id] = $this->known[$cache][$id] ?? ['label' => $this->text('gone.'.$dimension) ?? $this->text('gone.other') ?? $id, 'deleted' => true];
        }

        return $out;
    }

    /**
     * Every value a filter of this dimension can offer (FR-07), by name.
     *
     * @return list<array{id: string, label: string}>
     */
    public function choices(string $dimension, ReportViewer $viewer, string $language, ?string $search = null): array
    {
        $tenant = $this->context->tenantId();
        [$sql, $bindings] = match ($dimension) {
            'department' => ["SELECT id::text, coalesce(name->>?, name->>'en') AS label FROM departments WHERE tenant_id = ? AND deleted_at IS NULL", [$language, $tenant]],
            'queue' => ['SELECT id::text, name AS label, department_id FROM queues WHERE tenant_id = ? AND deleted_at IS NULL', [$tenant]],
            'team' => ['SELECT id::text, name AS label FROM teams WHERE tenant_id = ? AND deleted_at IS NULL', [$tenant]],
            'agent' => ["SELECT id::text, name AS label FROM users WHERE tenant_id = ? AND id IN (SELECT DISTINCT agent_id FROM reports_aggregates WHERE tenant_id = ? AND grain = 'day' AND agent_id IS NOT NULL)", [$tenant, $tenant]],
            'policy' => ['SELECT id::text, name AS label FROM sla_policies WHERE tenant_id = ?', [$tenant]],
            'template' => ["SELECT id::text, name || ' · ' || language AS label FROM sms_templates WHERE tenant_id = ? AND deleted_at IS NULL", [$tenant]],
            'gateway' => ['SELECT id::text, name AS label FROM sms_gateways WHERE tenant_id = ? AND deleted_at IS NULL', [$tenant]],
            'campaign' => ['SELECT id::text, name AS label FROM sms_broadcasts WHERE tenant_id = ?', [$tenant]],
            'connection' => ['SELECT connection_id AS id, account_name AS label FROM telegram_business_connections WHERE tenant_id = ?', [$tenant]],
            'endpoint' => ['SELECT id::text, display_name AS label FROM telegram_bots WHERE tenant_id = ? UNION ALL SELECT id::text, name FROM widgets WHERE tenant_id = ? AND deleted_at IS NULL', [$tenant, $tenant]],
            'macro' => ['SELECT id::text, name AS label FROM macros WHERE tenant_id = ?', [$tenant]],
            'rule' => ['SELECT id::text, name AS label FROM automation_rules WHERE tenant_id = ?', [$tenant]],
            'article' => ["SELECT v.article_id::text AS id, (array_agg(v.title ORDER BY (v.language = ?) DESC, v.language))[1] AS label FROM kb_article_variants v WHERE v.tenant_id = ? AND v.title <> '' GROUP BY v.article_id", [$language, $tenant]],
            'tag' => ["SELECT DISTINCT t AS id, t AS label FROM reports_aggregates a, unnest(a.tags) t WHERE a.tenant_id = ? AND a.grain = 'day'", [$tenant]],
            'channel', 'language', 'priority' => ["SELECT DISTINCT {$dimension} AS id, {$dimension} AS label FROM reports_aggregates WHERE tenant_id = ? AND grain = 'day' AND {$dimension} IS NOT NULL", [$tenant]],
            default => ["SELECT DISTINCT dims->>'{$this->plain($dimension)}' AS id, dims->>'{$this->plain($dimension)}' AS label FROM reports_aggregates WHERE tenant_id = ? AND grain = 'day' AND jsonb_exists(dims, '{$this->plain($dimension)}')", [$tenant]],
        };
        if ($dimension === 'agent' && ! $viewer->seesPeople) {
            return [];
        }
        $where = '';
        if (in_array($dimension, ['department', 'queue'], true) && in_array($viewer->scope, ['Dept', 'Team'], true)) {
            $where = ' WHERE '.($dimension === 'queue' ? 'q.department_id' : 'q.id::uuid').' = ANY(?::uuid[])';
            $bindings[] = Cast::toPgArray($viewer->departmentIds);
        }
        if ($search !== null && $search !== '') {
            $where .= ($where === '' ? ' WHERE ' : ' AND ').'q.label ILIKE ?';
            $bindings[] = '%'.addcslashes($search, '%_\\').'%';
        }
        $out = [];
        /** @var object{id: ?string, label: ?string} $row */
        foreach (DB::select("SELECT q.* FROM ({$sql}) q{$where} ORDER BY q.label, q.id LIMIT 200", $bindings) as $row) {
            if ($row->id !== null) {
                $out[] = ['id' => $row->id, 'label' => $this->word($dimension, $row->id) ?? $row->label ?? $row->id];
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{label: string, deleted: bool}>
     */
    private function look(string $dimension, array $ids, string $language): array
    {
        $list = Cast::toPgArray($ids);
        $rows = match ($dimension) {
            'department' => DB::select("SELECT id::text, coalesce(name->>?, name->>'en') AS label, deleted_at IS NOT NULL AS gone FROM departments WHERE id = ANY(?::uuid[])", [$language, $list]),
            'queue' => DB::select('SELECT id::text, name AS label, deleted_at IS NOT NULL AS gone FROM queues WHERE id = ANY(?::uuid[])', [$list]),
            'team' => DB::select('SELECT id::text, name AS label, deleted_at IS NOT NULL AS gone FROM teams WHERE id = ANY(?::uuid[])', [$list]),
            'agent' => DB::select('SELECT id::text, name AS label, false AS gone FROM users WHERE id = ANY(?::uuid[])', [$list]),
            'policy' => DB::select('SELECT id::text, name AS label, false AS gone FROM sla_policies WHERE id = ANY(?::uuid[])', [$list]),
            'template' => DB::select("SELECT id::text, name || ' · ' || language AS label, deleted_at IS NOT NULL AS gone FROM sms_templates WHERE id = ANY(?::uuid[])", [$list]),
            'gateway' => DB::select('SELECT id::text, name AS label, deleted_at IS NOT NULL AS gone FROM sms_gateways WHERE id = ANY(?::uuid[])', [$list]),
            'campaign' => DB::select('SELECT id::text, name AS label, false AS gone FROM sms_broadcasts WHERE id = ANY(?::uuid[])', [$list]),
            'connection' => DB::select('SELECT connection_id AS id, account_name AS label, false AS gone FROM telegram_business_connections WHERE connection_id = ANY(?::text[])', [$list]),
            'endpoint' => DB::select('SELECT id::text, display_name AS label, false AS gone FROM telegram_bots WHERE id::text = ANY(?::text[]) UNION ALL SELECT id::text, name, deleted_at IS NOT NULL FROM widgets WHERE id::text = ANY(?::text[])', [$list, $list]),
            'macro' => DB::select('SELECT id::text, name AS label, false AS gone FROM macros WHERE id = ANY(?::uuid[])', [$list]),
            'rule' => DB::select('SELECT id::text, name AS label, false AS gone FROM automation_rules WHERE id = ANY(?::uuid[])', [$list]),
            'article' => DB::select("SELECT v.article_id::text AS id, (array_agg(v.title ORDER BY (v.language = ?) DESC, v.language))[1] AS label, bool_or(a.deleted_at IS NOT NULL) AS gone
                 FROM kb_article_variants v JOIN kb_articles a ON a.id = v.article_id WHERE v.article_id = ANY(?::uuid[]) AND v.title <> '' GROUP BY v.article_id", [$language, $list]),
            default => null,
        };
        $out = [];
        if ($rows === null) {
            foreach ($ids as $id) {
                $out[$id] = ['label' => $this->word($dimension, $id) ?? $this->plainWord($id), 'deleted' => false];
            }

            return $out;
        }
        /** @var object{id: string, label: ?string, gone: bool} $row */
        foreach ($rows as $row) {
            $out[$row->id] = ['label' => $row->label === null || $row->label === '' ? $row->id : $row->label, 'deleted' => $row->gone];
        }

        return $out;
    }

    /** The word for a fixed value: a stage, a reason, a channel … */
    private function word(string $dimension, string $value): ?string
    {
        if ($dimension === 'language' || $dimension === 'country') {
            $name = __('ref.'.$dimension.'.'.$value);

            return is_string($name) && $name !== 'ref.'.$dimension.'.'.$value ? $name : null;
        }
        if ($dimension === 'opened') {
            return $value; // a day; the screen writes it the reader's way
        }

        return $this->text($dimension.'.'.str_replace([':', '.'], '_', $value));
    }

    private function text(string $key): ?string
    {
        $text = __('reports.value.'.$key);

        return is_string($text) && $text !== 'reports.value.'.$key ? $text : null;
    }

    private function plainWord(string $value): string
    {
        return ucfirst(str_replace(['_', ':'], [' ', ' · '], $value));
    }

    /** A dimension's own word, for a place where no value can be bound: letters and "_" only. */
    private function plain(string $dimension): string
    {
        return (string) preg_replace('/[^a-z_]/', '', $dimension);
    }
}
