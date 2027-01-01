<?php

declare(strict_types=1);

namespace App\Domain\Audit\Registry;

use Illuminate\Support\Facades\DB;

/**
 * The name of an audited object at the moment of the action (Doc 17 FR-01, BR-07): a later rename
 * or deletion does not make the entry unreadable.
 *
 * A customer is a number here, not a name. The entry cannot be changed later, and an erased
 * person's name must not stay in it; the viewer shows the live name beside the number for as long
 * as there is one. A ticket is its number for the same reason: its subject is the customer's text.
 */
final class ObjectLabels
{
    /** entity => [table, SQL of its name] */
    private const SOURCES = [
        'user' => ['users', 'name'],
        'role' => ['roles', 'name'],
        'department' => ['departments', "coalesce(name->>'en', name->>'am')"],
        'team' => ['teams', 'name'],
        'queue' => ['queues', 'name'],
        'ticket' => ['tickets', "'#' || number"],
        'kb_article_variant' => ['kb_article_variants', 'title'],
        'kb_category' => ['kb_categories', "coalesce(name->>'en', name->>'am')"],
        'automation_rule' => ['automation_rules', 'name'],
        'sla_policy' => ['sla_policies', 'name'],
        'form' => ['forms', 'name'],
        'field_definition' => ['field_definitions', 'key'],
        'macro' => ['macros', 'name'],
        'widget' => ['widgets', 'name'],
        'sms_gateway' => ['sms_gateways', 'name'],
        'sms_template' => ['sms_templates', 'name'],
        'sms_broadcast' => ['sms_broadcasts', 'name'],
        'telegram_bot' => ['telegram_bots', "'@' || username"],
        'tenant_setting' => ['tenant_settings', 'key'],
        'erasure_request' => ['erasure_requests', 'reference'],
        'audit_investigation' => ['audit_investigations', 'name'],
        'report_dashboard' => ['report_dashboards', 'name'],
        'report_schedule' => ['report_schedules', 'name'],
        'report_tv_screen' => ['report_tv_screens', 'label'],
    ];

    /** @return array{0: string, 1: list<string|null>} an SQL expression and its bindings */
    public static function sql(string $entity, ?string $entityId, ?string $given): array
    {
        if ($given !== null || $entityId === null) {
            return ['?', [$given]];
        }
        if ($entity === 'customer') {
            return ['?', ['C-'.strtoupper(substr($entityId, -8))]];
        }
        if ($entity === 'kb_article') {
            // The article's own title is the one of its source language.
            return ['(SELECT v.title FROM kb_article_variants v JOIN kb_articles a ON a.id = v.article_id AND a.source_language = v.language WHERE a.id = ?::uuid)', [$entityId]];
        }
        if (! isset(self::SOURCES[$entity])) {
            return ['?', [null]];
        }
        [$table, $name] = self::SOURCES[$entity];

        return ["(SELECT ({$name})::text FROM {$table} WHERE id = ?::uuid)", [$entityId]];
    }

    /**
     * The names of these objects as they are now, for reading; what is gone has none.
     *
     * @param  array<string, list<string>>  $ids  kind of object => ids
     * @return array<string, string> id => name
     */
    public static function names(array $ids): array
    {
        $names = [];
        foreach ($ids as $entity => $list) {
            if ($entity === 'customer' || ! isset(self::SOURCES[$entity]) || $list === []) {
                continue;
            }
            [$table, $name] = self::SOURCES[$entity];
            /** @var list<object{id: string, name: string|null}> $rows */
            $rows = DB::select("SELECT id, ({$name})::text AS name FROM {$table} WHERE id IN (".implode(',', array_fill(0, count($list), '?')).')', $list);
            foreach ($rows as $row) {
                if ($row->name !== null) {
                    $names[$row->id] = $row->name;
                }
            }
        }

        return $names;
    }
}
