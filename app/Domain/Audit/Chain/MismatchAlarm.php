<?php

declare(strict_types=1);

namespace App\Domain\Audit\Chain;

use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\RunsWithinTenant;
use Illuminate\Support\Facades\Log;

/**
 * A chain that does not match is the one red alarm of this document (Doc 17 FR-12, FR-18, EC-12).
 * The severity is the same for a broken disk and for tampering, until somebody has shown which.
 *
 * @phpstan-import-type Report from ChainVerifier
 */
final class MismatchAlarm
{
    use RunsWithinTenant;

    public const RUNBOOK = 'docs/runbooks/audit-mismatch.md';

    public function __construct(private readonly AuditLogger $audit) {}

    /** @param Report $report */
    public function raiseIfBroken(array $report): bool
    {
        foreach ($report['days'] as $day) {
            if ($day['break'] === null) {
                continue;
            }
            $break = $day['break'];
            Log::critical('AUDIT CHAIN MISMATCH', [
                'metric' => 'audit.verify_mismatch', 'severity' => 'sev1', 'runbook' => self::RUNBOOK, 'tenant_id' => $report['tenant_id'],
                'day' => $day['day'], 'position' => $break['position'], 'kind' => $break['kind'], 'audit_id' => $break['audit_id'], 'verification_id' => $report['id'],
            ]);
            $this->withinTenant($report['tenant_id'], fn () => $this->audit->record(
                'audit.verify.mismatch', 'audit_verification', $report['id'], AuditActor::System,
                ['day' => $day['day'], 'position' => $break['position'], 'kind' => $break['kind'], 'entry_id' => $break['audit_id']],
            ));

            return true;
        }

        return false;
    }
}
