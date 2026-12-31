<?php

declare(strict_types=1);

namespace App\Domain\Reports\Schedules;

use RuntimeException;

/** Why a schedule cannot be saved or resumed: the field it is about and a key of reports_exports.schedule.refused.* */
final class ScheduleRefused extends RuntimeException
{
    public function __construct(public readonly string $field, public readonly string $reason)
    {
        parent::__construct($field.': '.$reason);
    }
}
