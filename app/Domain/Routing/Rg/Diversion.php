<?php

declare(strict_types=1);

namespace App\Domain\Routing\Rg;

/** Every way a ticket could leave a queue — BR-02 permits exactly one for RG. */
enum Diversion: string
{
    case Rule = 'rule';
    case Boost = 'boost';
    case Strategy = 'strategy';
    case BulkManual = 'bulk_manual';
    case AiSuggestion = 'ai_suggestion';
    case RuleTransfer = 'rule_transfer';
    case Automation = 'automation';
    /** Doc 06 FR-22: a department transfer by one staff member — NOT BR-02's exception (advisor ruling, strict reading). */
    case ManualTransfer = 'manual_transfer';
    /** Doc 06 FR-20: merged away into another ticket — not the exception either. */
    case Merge = 'merge';
    /** Doc 11 FR-18: a restructure wizard's move to the operator's chosen queue. */
    case Restructure = 'restructure';
    case IndividualManualReassign = 'individual_manual_reassign';
}
