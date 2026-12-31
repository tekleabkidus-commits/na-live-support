<?php

declare(strict_types=1);

namespace App\Console\Commands\Audit;

use App\Domain\Audit\Chain\ChainVerifier;
use App\Domain\Audit\Chain\MismatchAlarm;
use App\Domain\Audit\Chain\ReportSigner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Doc 17 FR-13: check a company's audit chain and print a signed report.
 *
 *   php artisan audit:verify {company id} 2027-01-01 2027-01-31 --out=report.json
 *   php artisan audit:verify --public-key
 */
final class AuditVerifyCommand extends Command
{
    protected $signature = 'audit:verify {tenant? : id of the company} {from? : first day, YYYY-MM-DD} {to? : last day, the same as the first when left out}
                            {--out= : write the signed report to this file} {--public-key : print the key that reports are signed with}
                            {--check= : check the signature of a report file}';

    protected $description = 'Walk the audit chain of a company and print a signed verification report (Doc 17 FR-13)';

    public function handle(ChainVerifier $verifier, MismatchAlarm $alarm): int
    {
        if ($this->option('public-key')) {
            $this->line(ReportSigner::publicKey());

            return self::SUCCESS;
        }
        if (is_string($file = $this->option('check'))) {
            return $this->check($file);
        }

        $tenant = $this->argument('tenant');
        $from = $this->day($this->argument('from'));
        $to = $this->day($this->argument('to') ?? $this->argument('from'));
        if (! is_string($tenant) || ! Str::isUuid($tenant) || $from === null || $to === null || $to < $from) {
            $this->error('Give the id of the company and one or two days: audit:verify {company} 2027-01-01 2027-01-31');

            return self::INVALID;
        }

        $report = $verifier->verify($tenant, $from, $to, 'command');
        $signed = json_encode(ReportSigner::sign($report), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (is_string($out = $this->option('out'))) {
            file_put_contents($out, $signed."\n");
        } else {
            $this->line($signed);
        }

        $broken = $alarm->raiseIfBroken($report);
        foreach ($report['days'] as $day) {
            if ($day['break'] !== null) {
                $this->error(sprintf('MISMATCH on %s at position %s: %s (entry %s). Next step: %s', $day['day'], $day['break']['position'] ?? '-', $day['break']['kind'], $day['break']['audit_id'] ?? '-', MismatchAlarm::RUNBOOK));
            }
        }
        $this->info(sprintf('audit:verify: %s, %d day(s), %d entries', $report['status'], count($report['days']), $report['entries_checked']));

        return $broken ? self::FAILURE : self::SUCCESS;
    }

    private function check(string $file): int
    {
        $signed = json_decode((string) @file_get_contents($file), true);
        $signature = is_array($signed) ? $signed['signature'] ?? null : null;
        if (is_array($signed) && is_array($signed['report'] ?? null) && is_array($signature) && is_string($signature['value'] ?? null) && is_string($signature['public_key'] ?? null)) {
            /** @var array{report: array<string, mixed>, signature: array{algorithm: string, public_key: string, value: string}} $signed */
            if (ReportSigner::isValid($signed) && $signed['signature']['public_key'] === ReportSigner::publicKey()) {
                $this->info('The report was made by this system and was not changed.');

                return self::SUCCESS;
            }
        }
        $this->error('This is not an unchanged report of this system.');

        return self::FAILURE;
    }

    private function day(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && CarbonImmutable::parse($value, 'UTC')->toDateString() === $value ? $value : null;
    }
}
