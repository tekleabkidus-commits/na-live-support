<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use App\Domain\Reports\Registry\Dimensions;
use App\Domain\Reports\Support\Cast;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * What a value of a dimension is called today. A thing that was deleted keeps its name and says that it is gone (EC-11);
 * a person's name is given to those only who may see people's figures (BR-04).
 *
 * A name in an answer belongs to a row the viewer's scope let through. A name somebody asks for — a filter, a list to choose
 * from — does not, so `chosen()` and `choices()` look first whether this viewer has anything to do with it (US-03, SEC-05).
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
                $out[''] = $this->none($dimension);
            } elseif ($id === ReportFilters::NONE) {
                $out[$id] = $this->none($dimension);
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
     * The names of values that stand in a filter: of an address, a shared dashboard, a schedule. One that lies outside the
     * viewer's part is not named, and it looks the same as one that never existed (C-10).
     *
     * @param  list<string>  $ids
     * @return array<string, array{label: string, deleted: bool}>
     */
    public function chosen(string $dimension, array $ids, ReportViewer $viewer, string $language): array
    {
        $names = $this->of($dimension, $ids, $viewer, $language);
        $rule = PanelSpec::named($dimension) ? $this->inPart($dimension, $viewer) : null;
        if ($rule === null) {
            return $names;
        }
        $sql = (new Sql)->add('SELECT q.id FROM unnest(?::text[]) q(id) WHERE ', Cast::toPgArray(array_map(strval(...), array_keys($names))))->append($rule);
        $seen = array_column(DB::select($sql->text, $sql->bindings), 'id');
        foreach (array_keys($names) as $id) {
            if ($id !== '' && $id !== ReportFilters::NONE && $id !== $viewer->userId && ! in_array((string) $id, $seen, true)) {
                $names[$id] = ['label' => $this->text($dimension === 'agent' ? 'hidden_agent' : 'hidden_value') ?? '—', 'deleted' => false];
            }
        }

        return $names;
    }

    /**
     * Every value a filter of this dimension can offer this viewer (FR-07), by name: what occurs in the part of the numbers
     * they see, and the departments and queues of their scope even before anything happened there.
     *
     * @return list<array{id: string, label: string}>
     */
    public function choices(string $dimension, ReportViewer $viewer, string $language, ?string $search = null): array
    {
        if ($dimension === 'agent' && ! $viewer->seesPeople) {
            return [];
        }
        $tenant = $this->context->tenantId();
        $rows = MetricQuery::scope($viewer);
        [$sql, $bindings] = match ($dimension) {
            'department' => ["SELECT id::text, coalesce(name->>?, name->>'en') AS label FROM departments WHERE tenant_id = ? AND deleted_at IS NULL", [$language, $tenant]],
            'queue' => ['SELECT id::text, name AS label FROM queues WHERE tenant_id = ? AND deleted_at IS NULL', [$tenant]],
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
            'tag' => ["SELECT DISTINCT t AS id, t AS label FROM reports_aggregates a, unnest(a.tags) t WHERE a.tenant_id = ? AND a.grain = 'day'".$rows->text, [$tenant, ...$rows->bindings]],
            'channel', 'language', 'priority' => ["SELECT DISTINCT a.{$dimension} AS id, a.{$dimension} AS label FROM reports_aggregates a WHERE a.tenant_id = ? AND a.grain = 'day' AND a.{$dimension} IS NOT NULL".$rows->text, [$tenant, ...$rows->bindings]],
            default => ["SELECT DISTINCT a.dims->>'{$this->plain($dimension)}' AS id, a.dims->>'{$this->plain($dimension)}' AS label FROM reports_aggregates a WHERE a.tenant_id = ? AND a.grain = 'day' AND jsonb_exists(a.dims, '{$this->plain($dimension)}')".$rows->text, [$tenant, ...$rows->bindings]],
        };
        $rule = PanelSpec::named($dimension) ? $this->inPart($dimension, $viewer) : null;
        $where = $rule === null ? '' : ' WHERE '.$rule->text;
        array_push($bindings, ...($rule->bindings ?? []));
        if ($search !== null && $search !== '') {
            $where .= ($where === '' ? ' WHERE ' : ' AND ').'q.label ILIKE ?';
            $bindings[] = '%'.addcslashes($search, '%_\\').'%';
        }
        $out = [];
        if (($search === null || $search === '') && $this->someWithout($dimension, $rows)) {
            $out[] = ['id' => ReportFilters::NONE, 'label' => $this->none($dimension)['label']]; // "no queue", "nobody": first, and only where there is something of it
        }
        /** @var object{id: ?string, label: ?string} $row */
        foreach (DB::select("SELECT q.* FROM ({$sql}) q{$where} ORDER BY q.label, q.id LIMIT 200", $bindings) as $row) {
            if ($row->id !== null) {
                $out[] = ['id' => $row->id, 'label' => $this->word($dimension, $row->id) ?? ($row->label === null ? $row->id : $this->inWords($dimension, $row->label))];
            }
        }

        return $out;
    }

    /** Is there anything in this viewer's part of the numbers that could have a value of this dimension and has none? */
    private function someWithout(string $dimension, Sql $scope): bool
    {
        $column = Dimensions::COLUMNS[$dimension] ?? null;
        $sql = (new Sql)->add('SELECT 1 AS yes FROM reports_aggregates a WHERE a.tenant_id = ?', $this->context->tenantId())->add(" AND a.grain = 'day'");
        if ($column === null) {
            $sql->add(' AND jsonb_exists(a.dims, ?)', $dimension);
        }
        $sql->append(MetricQuery::matches($dimension, [ReportFilters::NONE]))->append($scope)->add(' LIMIT 1');

        return DB::selectOne($sql->text, $sql->bindings) !== null;
    }

    /**
     * The condition "q.id is of this viewer's part of the company", or null when that is all of it.
     *
     * Department and queue: those of the scope. Everything: what stands in the stored numbers the viewer's own rows are
     * read from, by the same condition (MetricQuery::scope).
     */
    private function inPart(string $dimension, ReportViewer $viewer): ?Sql
    {
        $tenant = $this->context->tenantId();
        $noRg = $dimension === 'queue' && ! $viewer->seesRg ? new Sql('q.id NOT IN (SELECT r.id::text FROM queues r WHERE r.tenant_id = ? AND r.is_rg)', [$tenant]) : null;
        if ($viewer->seesAll()) {
            return $noRg;
        }
        $column = Dimensions::COLUMNS[$dimension] ?? null;
        $sql = new Sql('(');
        if ($viewer->scope === 'Team' && $dimension === 'team') {
            return new Sql('q.id = ANY(?::text[])', [Cast::toPgArray($viewer->teamIds)]);
        }
        if ($column === 'team_ids') {
            $sql->add('q.id IN (SELECT t.item::text FROM reports_aggregates a CROSS JOIN LATERAL unnest(a.team_ids) t(item)');
        } elseif ($column !== null) {
            $sql->add("q.id IN (SELECT a.{$column}::text FROM reports_aggregates a");
        } else {
            $sql->add('q.id IN (SELECT a.dims->>? FROM reports_aggregates a', $dimension);
        }
        $sql->add(" WHERE a.tenant_id = ? AND a.grain = 'day'", $tenant)->append(MetricQuery::scope($viewer))->add(')');
        if ($viewer->within === null && in_array($viewer->scope, ['Dept', 'Team'], true)) {
            $mine = Cast::toPgArray($viewer->departmentIds);
            if ($dimension === 'department') {
                $sql->add(' OR q.id = ANY(?::text[])', $mine);
            } elseif ($dimension === 'queue') {
                $sql->add(' OR q.id IN (SELECT m.id::text FROM queues m WHERE m.tenant_id = ? AND m.department_id = ANY(?::uuid[]))', $tenant, $mine);
            }
        }
        $sql->add(')');

        return $noRg === null ? $sql : $sql->add(' AND ')->append($noRg);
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
            $out[$row->id] = ['label' => $row->label === null || $row->label === '' ? $row->id : $this->inWords($dimension, $row->label), 'deleted' => $row->gone];
        }

        return $out;
    }

    /** One SMS template exists once per language: "Announcement · am" is for machines, "Announcement · Amharic" for people. */
    private function inWords(string $dimension, string $label): string
    {
        $cut = $dimension === 'template' ? strrpos($label, ' · ') : false;

        return $cut === false ? $label : substr($label, 0, $cut).' · '.($this->word('language', substr($label, $cut + 4)) ?? substr($label, $cut + 4));
    }

    /** The word for a fixed value: a stage, a reason, a channel … */
    private function word(string $dimension, string $value): ?string
    {
        if ($dimension === 'language' || $dimension === 'country') {
            $name = __('ref.'.$dimension.'.'.$value);

            return is_string($name) && $name !== 'ref.'.$dimension.'.'.$value ? $name : null;
        }
        if ($dimension === 'opened') {
            return str_replace('..', ' – ', $value); // a day; the screen writes it the reader's way
        }
        if ($dimension === 'permission') {
            $name = __('perm.'.$value); // as the roles page says it

            return is_string($name) && $name !== 'perm.'.$value ? $name : $value;
        }
        if ($dimension === 'weekday') {
            return $this->text('weekday.'.$value);
        }
        if ($dimension === 'hour') {
            return sprintf('%02d:00–%02d:00', (int) $value, (int) $value + 1);
        }
        if ($dimension === 'moment') {
            return str_replace('T', ' ', substr($value, 0, 16));
        }

        return $this->text($dimension.'.'.str_replace([':', '.'], '_', $value));
    }

    /** @return array{label: string, deleted: bool} */
    private function none(string $dimension): array
    {
        return ['label' => $this->text('none.'.$dimension) ?? $this->text('none.other') ?? '—', 'deleted' => false];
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
