<?php

declare(strict_types=1);

namespace App\Domain\Audit\Registry;

use Illuminate\Support\Str;

/**
 * registries/audit-matrix.php, read once per process (Doc 17 FR-03, T-02).
 *
 * An unknown key is `high`: a class nobody chose must not become the open one. The gate
 * `audit-matrix` keeps that case out of a release.
 *
 * @phpstan-type Matrix array{high: list<string>, standard: list<string>, absent: list<string>, absent_when: array<string, array<string, bool>>, identity: array<string, list<string>>, raise: array<string, array<string, list<string|bool>>>, exempt: array<string, string>}
 */
final class AuditMatrix
{
    public const STANDARD = 'standard';

    public const HIGH = 'high';

    /** First segment of a key that belongs to a group with another name. */
    private const MODULES = [
        'agent' => 'org', 'user_skills' => 'routing', 'field' => 'forms', 'form' => 'forms', 'channel' => 'telegram',
        'csat' => 'forms', 'tenant' => 'settings', 'hours' => 'settings', 'retention' => 'audit', 'subject_export' => 'privacy',
        'erasure' => 'privacy', 'report' => 'reports', 'supervision' => 'reports', 'translation' => 'languages', 'staff' => 'org',
        'features' => 'settings', 'config' => 'settings', 'change' => 'settings', 'messaging' => 'settings', 'notification' => 'settings',
    ];

    /**
     * Payload field => the kind of object it names. An entry lists them as its secondary objects
     * (FR-01: "merge targets, transfer destinations"), so that their timelines show it as well.
     */
    private const OBJECT_FIELDS = [
        'ticket_id' => 'ticket', 'source_ticket_id' => 'ticket', 'target_ticket_id' => 'ticket', 'new_ticket_id' => 'ticket', 'origin_ticket_id' => 'ticket',
        'customer_id' => 'customer', 'merged_id' => 'customer', 'restored_id' => 'customer', 'new_customer_id' => 'customer',
        'from_customer_id' => 'customer', 'to_customer_id' => 'customer',
        'conversation_id' => 'conversation',
        'user_id' => 'user', 'new_assignee_id' => 'user', 'old_assignee_id' => 'user', 'previous_assignee_id' => 'user', 'admin_id' => 'user',
        'requested_by' => 'user', 'from_target_user_id' => 'user', 'new_holder_id' => 'user', 'previous_holder_id' => 'user',
        'role_id' => 'role', 'old_role_id' => 'role', 'new_role_id' => 'role',
        'department_id' => 'department', 'old_department_id' => 'department', 'new_department_id' => 'department',
        'queue_id' => 'queue', 'rg_queue_id' => 'queue', 'placed_queue_id' => 'queue', 'moved_to_queue_id' => 'queue', 'parked_queue_id' => 'queue', 'target_queue_id' => 'queue', 'default_queue_id' => 'queue',
        'team_id' => 'team', 'article_id' => 'kb_article', 'variant_id' => 'kb_article_variant', 'template_id' => 'sms_template',
        'gateway_id' => 'sms_gateway', 'broadcast_id' => 'sms_broadcast', 'widget_id' => 'widget', 'rule_id' => 'automation_rule',
        'policy_id' => 'sla_policy', 'form_id' => 'form', 'field_id' => 'field_definition', 'macro_id' => 'macro',
    ];

    /** @var Matrix|null */
    private static ?array $matrix = null;

    /** @var array<string, string>|null key => class */
    private static ?array $classes = null;

    /** @param array<string, mixed> $payload */
    public static function visibility(string $actionKey, array $payload = []): string
    {
        if ((self::classes()[$actionKey] ?? self::HIGH) === self::HIGH) {
            return self::HIGH;
        }

        foreach (self::matrix()['raise'][$actionKey] ?? [] as $field => $patterns) {
            $value = $payload[$field] ?? null;
            foreach ($patterns as $pattern) {
                if (is_string($pattern) ? is_string($value) && Str::is($pattern, $value) : $value === $pattern) {
                    return self::HIGH;
                }
            }
        }

        return self::STANDARD;
    }

    /** @return list<string> the keys whose entries do not exist for a reader without customers.rg_flag.view */
    public static function absentKeys(): array
    {
        return self::matrix()['absent'];
    }

    /** @return array<string, array<string, bool>> key => the payload fields that make one of its entries absent as well */
    public static function absentWhen(): array
    {
        return self::matrix()['absent_when'];
    }

    /** @return list<string> payload fields that only a reader with customers.rg_flag.view is shown */
    public static function absentFields(): array
    {
        return array_values(array_unique(array_merge(...array_map(array_keys(...), array_values(self::matrix()['absent_when'])))));
    }

    /** @return list<string> payload fields that hold an identity value, stored in full (FR-04) */
    public static function identityFields(string $actionKey): array
    {
        return self::matrix()['identity'][$actionKey] ?? [];
    }

    public static function module(string $actionKey): string
    {
        $first = strtok($actionKey, '.');

        return self::MODULES[$first] ?? (string) $first;
    }

    /** @return array<string, list<string>> module => its action keys, both sorted */
    public static function byModule(): array
    {
        $modules = [];
        foreach (array_keys(self::classes()) as $key) {
            $modules[self::module($key)][] = $key;
        }
        array_walk($modules, static fn (array &$keys) => sort($keys));
        ksort($modules);

        return $modules;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{type: string, id: string}>
     */
    public static function secondaryObjects(array $payload, string $entity, ?string $entityId): array
    {
        $objects = [];
        foreach (self::OBJECT_FIELDS as $field => $type) {
            $id = $payload[$field] ?? null;
            if (is_string($id) && Str::isUuid($id) && ! ($type === $entity && $id === $entityId)) {
                $objects[$type.$id] = ['type' => $type, 'id' => $id];
            }
        }

        return array_values($objects);
    }

    /** @return array<string, string> payload field => the kind of object it names */
    public static function objectFields(): array
    {
        return self::OBJECT_FIELDS;
    }

    /** @return array<string, string> key => reason */
    public static function exempt(): array
    {
        return self::matrix()['exempt'];
    }

    /** @return array<string, string> */
    private static function classes(): array
    {
        return self::$classes ??= array_fill_keys(self::matrix()['standard'], self::STANDARD) + array_fill_keys(self::matrix()['high'], self::HIGH);
    }

    /** @return Matrix */
    private static function matrix(): array
    {
        if (self::$matrix === null) {
            /** @var Matrix $matrix */
            $matrix = require base_path('registries/audit-matrix.php');
            self::$matrix = $matrix;
        }

        return self::$matrix;
    }
}
