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

    /**
     * Entries that were gone before they were linked: nothing but the owner of the tables can do
     * that. The day they stood in is broken from now on (AuditChain), and this tells of it at once.
     *
     * @param  list<array{day: string, audit_id: string}>  $lost
     */
    public function raiseForLost(string $tenantId, array $lost): void
    {
        foreach ($lost as $entry) {
            Log::critical('AUDIT CHAIN MISMATCH', [
                'metric' => 'audit.verify_mismatch', 'severity' => 'sev1', 'runbook' => self::RUNBOOK, 'tenant_id' => $tenantId,
                'day' => $entry['day'], 'position' => null, 'kind' => 'entry_missing', 'audit_id' => $entry['audit_id'],
            ]);
            $this->withinTenant($tenantId, fn () => $this->audit->record(
                'audit.verify.mismatch', 'audit_verification', null, AuditActor::System,
                ['day' => $entry['day'], 'position' => null, 'kind' => 'entry_missing', 'entry_id' => $entry['audit_id']],
            ));
        }
    }

    /**
     * One alarm and one entry for each day that is broken.
     *
     * @param  Report  $report
     */
    public function raiseIfBroken(array $report): bool
    {
        $broken = false;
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
            $broken = true;
        }

        return $broken;
    }
}
