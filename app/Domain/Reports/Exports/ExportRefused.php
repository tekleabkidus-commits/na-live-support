<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use RuntimeException;

/**
 * A file that must not be made. The reason is a key of reports_exports.refused.*, so the person reads what happened in their
 * own language (EC-10); it is never tried again.
 */
final class ExportRefused extends RuntimeException
{
    public const GONE = 'person_off';          // the account was switched off

    public const NO_EXPORT = 'no_export';      // the right to export was taken away

    public const NO_VIEW = 'no_view';          // no right to reports at all any more

    public const PEOPLE = 'people';            // people's own figures were in it and may not be seen any more

    public const TARGET = 'target_gone';       // the dashboard was deleted or is not shared any more

    public const INVALID = 'invalid';          // the request itself makes no sense

    public function __construct(public readonly string $reason, public readonly ?string $detail = null)
    {
        parent::__construct($detail ?? $reason);
    }
}
