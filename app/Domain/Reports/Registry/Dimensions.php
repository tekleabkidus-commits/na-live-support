<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry;

/** The ways a number can be cut: the columns of the store, and the family dimensions inside `dims`. */
final class Dimensions
{
    /** The global filter bar (FR-07), as name → column. */
    public const COLUMNS = [
        'department' => 'department_id', 'queue' => 'queue_id', 'team' => 'team_ids', 'agent' => 'agent_id',
        'channel' => 'channel', 'language' => 'language', 'priority' => 'priority', 'tag' => 'tags',
    ];

    /** Family dimensions. `true` = its values are identifiers with a name of their own (looked up when shown). */
    public const FAMILY = [
        'policy' => true, 'stage' => false, 'template' => true, 'gateway' => true, 'country' => false, 'campaign' => true,
        'connection' => true, 'endpoint' => true, 'intent' => false, 'reason' => false, 'score' => false, 'source' => false, 'path' => false,
        'step' => false, 'result' => false, 'kind' => false, 'by' => false, 'article' => true, 'surface' => false, 'provider' => false,
        'macro' => true, 'rule' => true, 'opened' => false, 'band' => false, 'event' => false, 'permission' => false, 'status' => false, 'task' => false, 'ended' => false, 'how' => false, 'line' => false, 'currency' => false,
    ];

    /** Facts that are an amount of money: a sum of two currencies would be no sum. */
    public const MONEY = ['ai.cost', 'sms.cost'];

    public const TICKET = ['department', 'queue', 'team', 'agent', 'channel', 'language', 'tag', 'priority'];

    /** The same for work that nobody holds yet. By person or team it would say 0 for everybody, which reads like an answer. */
    public const WAITING = ['department', 'queue', 'channel', 'language', 'tag', 'priority'];

    public const NAMED = ['department', 'queue', 'team', 'agent'];

    /**
     * Cuts by the clock, for the list behind one cell of a heat map (weekday 1 = Monday, hour 0–23) or one point of an
     * hourly line (`moment`, the instant the hour begins). No number can be filtered by them, only its list (BR-06).
     */
    public const CLOCK = ['weekday', 'hour', 'moment'];

    public static function known(string $name): bool
    {
        return isset(self::COLUMNS[$name]) || isset(self::FAMILY[$name]) || in_array($name, self::CLOCK, true);
    }
}
