<?php

declare(strict_types=1);

namespace App\Domain\Macros;

use App\Domain\Tickets\Priority\ChangePriority;
use App\Domain\Tickets\Tags\TicketTags;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;

/**
 * Doc 12 FR-14 / EC-09 — bundled actions applied on insert-and-send, with
 * PER-CAPABILITY HONESTY: the text inserts regardless; each bundled action
 * runs THROUGH ITS OWNING DOOR as the INSERTING AGENT and, where the agent
 * lacks the capability, is SKIPPED with an inline notice — no silent
 * privilege, no silent drop (EC-09's own words). Doc 07's composer renders
 * the outcome list.
 */
final class BundledActions
{
    /** What each act asks of the person who sends: the key of its owning door. */
    private const NEEDS = [
        'set_status' => 'tickets.status.change',
        'set_priority' => 'tickets.priority.change',
        'add_tags' => 'tickets.tags.manage',
    ];

    public function __construct(
        private readonly CapabilityMapProvider $capabilities,
        private readonly TicketTransitionService $transitions,
        private readonly ChangePriority $priority,
        private readonly TicketTags $tags,
    ) {}

    /**
     * @param  list<array{type: string, value: mixed}>  $bundled
     * @return list<array{type: string, outcome: string, notice_key?: string}>
     */
    public function applyOnSend(Ticket $ticket, array $bundled, User $agent): array
    {
        $map = $this->capabilities->mapFor($agent);
        $out = [];
        foreach ($bundled as $action) {
            $needed = self::NEEDS[$action['type']] ?? null;
            if ($needed === null || ! $map->allows($needed)) {
                // EC-09: text inserted, the bundled action skipped WITH a notice.
                $out[] = ['type' => (string) $action['type'], 'outcome' => 'skipped', 'notice_key' => 'workflow.macros.bundled_skipped'];

                continue;
            }
            $value = is_string($action['value']) ? $action['value'] : '';
            try {
                match ($action['type']) {
                    'set_status' => $this->transitions->transition($ticket->fresh() ?? $ticket, TicketStatus::from($value), TransitionContext::staff($agent)),
                    'set_priority' => $this->priority->change($ticket->fresh() ?? $ticket, $value, $agent),
                    'add_tags' => $this->tags->add($ticket->fresh() ?? $ticket, array_values(array_filter((array) $action['value'], 'is_string')), $agent),
                };
                $out[] = ['type' => (string) $action['type'], 'outcome' => 'applied'];
            } catch (\Throwable $e) {
                $out[] = ['type' => (string) $action['type'], 'outcome' => 'skipped', 'notice_key' => 'workflow.macros.bundled_failed'];
            }
        }

        return $out;
    }

    /** @return list<array{type: string, value: mixed}> */
    public static function decode(?string $json): array
    {
        $out = [];
        foreach ((array) json_decode($json ?? '[]', true, 8) as $action) {
            if (is_array($action) && is_string($action['type'] ?? null) && isset(self::NEEDS[$action['type']])) {
                $out[] = ['type' => $action['type'], 'value' => $action['value'] ?? null];
            }
        }

        return $out;
    }

    /**
     * FR-14: the chips — "so agents know a macro does more than text" — and, before anybody presses,
     * which of them this person's role does not allow (EC-09).
     *
     * @return list<array{type: string, label: string, allowed: bool}>
     */
    public function describe(?string $json, User $agent): array
    {
        $map = $this->capabilities->mapFor($agent);

        return array_map(static fn (array $action): array => [
            'type' => $action['type'],
            'label' => self::label($action),
            'allowed' => $map->allows(self::NEEDS[$action['type']]),
        ], self::decode($json));
    }

    /** @param  array{type: string, value: mixed}  $action */
    public static function label(array $action): string
    {
        $words = array_filter((array) $action['value'], is_string(...));
        $named = match ($action['type']) {
            'set_status' => array_map(static fn (string $word): string => (string) __('tickets.status.'.$word), $words),
            'set_priority' => array_map(static fn (string $word): string => (string) __('tickets.priority.'.$word), $words),
            default => $words,
        };

        return (string) __('inbox.composer.macro_does_'.$action['type'], ['value' => implode(', ', $named)]);
    }
}
