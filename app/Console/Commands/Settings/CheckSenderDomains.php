<?php

declare(strict_types=1);

namespace App\Console\Commands\Settings;

use App\Domain\Branding\Senders\SenderDomains;
use App\Support\Operations\RunsAlone;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/**
 * Doc 16 EC-11, SEC-03: reads the DNS records of every address a company sends from. A record that
 * went away is noticed within the hour, by this and not by a customer's junk folder.
 */
final class CheckSenderDomains extends Command
{
    use RunsAlone;
    use VisitsActiveTenants;

    protected $signature = 'branding:check-senders';

    protected $description = 'Read the DNS records of the companies\' sender addresses (Doc 16 EC-11)';

    public function handle(SenderDomains $domains): int
    {
        $failed = $this->visitActiveTenants(
            'Doc 16 EC-11: companies that send from their own address',
            "SELECT tenant_id FROM theme_versions WHERE payload->'senders' IS NOT NULL UNION SELECT tenant_id FROM theme_drafts",
            static function () use ($domains): void {
                $domains->observe();
            },
            $this->stillAlone(...),
        );

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
