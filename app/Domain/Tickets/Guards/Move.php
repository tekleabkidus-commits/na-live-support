<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Guards;

/**
 * Every act that can change where a ticket sits (queue, department) or who holds it. A door
 * names its act; the bound MoveGuard decides. The three SYSTEM cases have exactly one legal
 * caller each (MoveGuardSweepTest pins them).
 */
enum Move: string
{
    /** Doc 06 FR-22: a staff member transfers one ticket to another department. */
    case StaffTransfer = 'staff_transfer';
    /** Doc 12 FR-03: an automation rule transfers a ticket (the system transfer door). */
    case RuleTransfer = 'rule_transfer';
    /** Doc 06 FR-15 "others" door / Doc 11 FR-15: one staff member gives one ticket to a person. */
    case StaffAssign = 'staff_assign';
    /** Doc 06 FR-15/FR-16: a staff member takes the ticket for themselves — the claim door, and "a reply is a claim". */
    case Claim = 'claim';
    /** Doc 06 FR-20: the ticket is merged away into another ticket. */
    case Merge = 'merge';
    /** Doc 11 FR-18: a restructure wizard moves the ticket to the operator's chosen queue. */
    case Restructure = 'restructure';
    /** Doc 11 FR-01/FR-18: the wizard moves the ticket into the queue that REPLACES a deleted special queue. SYSTEM — ChunkedMover only. */
    case QueueReplacement = 'queue_replacement';
    /** Doc 11 FR-08: the routing engine's own placement. SYSTEM — RoutingPipeline only. */
    case RoutingRun = 'routing_run';
    /** Doc 11 FS-04: the routing engine parks a ticket after an engine error. SYSTEM — RoutingPipeline only. */
    case EngineErrorPark = 'engine_error_park';
    /** Doc 06 FR-09: staff mark the ticket as spam — it leaves every queue and every metric (single and group door). */
    case Spam = 'spam';
    /** Doc 06 FR-25: a GROUP action resolves or closes the ticket (the single resolve/close doors do not name this). */
    case BulkEnd = 'bulk_end';
    /** Doc 06 FR-25: a GROUP action gives the ticket to a person. Not the single "others" door: Doc 11 BR-02 excepts only the INDIVIDUAL reassign. */
    case BulkAssign = 'bulk_assign';
    /** Doc 06 FR-25: a GROUP action transfers the ticket to another department. */
    case BulkTransfer = 'bulk_transfer';

    /**
     * The ticket keeps the department it carries. ADR 0038: the queue it lies in is exchanged for another. FS-04: it waits
     * in the default queue until routing works again, and routing goes by the department that the ticket carries: the one
     * somebody chose must still be there then. In the gambling-help queue a parked ticket takes that queue's department (N-11).
     */
    public function keepsDepartment(bool $helpQueue = false): bool
    {
        return $this === self::QueueReplacement || ($this === self::EngineErrorPark && ! $helpQueue);
    }
}
