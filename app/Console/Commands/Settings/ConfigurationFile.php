<?php

declare(strict_types=1);

namespace App\Console\Commands\Settings;

use App\Domain\Settings\Transfer\ImportRun;
use App\Domain\Settings\Transfer\TransferRefused;
use App\Domain\Settings\Transfer\Transfers;
use App\Models\User;
use App\Support\Tenancy\RunsWithinTenant;
use App\Support\Values\Scalar;
use Illuminate\Console\Command;

/**
 * Configuration files for whoever runs the platform (Doc 16 SEC-04, US-03; Doc 18 FR-25): the file
 * that is kept with a release, and the first configuration of a new company. A company's own admins
 * reach their own workspace only, on the page; from here a file can go into any of them.
 *
 *   php artisan configuration:file export <tenant> --as=<email of an admin there> --to=file.json
 *   php artisan configuration:file import <tenant> file.json --as=<email>           shows every change
 *   php artisan configuration:file import <tenant> file.json --as=<email> --apply   applies what is ready
 */
final class ConfigurationFile extends Command
{
    use RunsWithinTenant;

    protected $signature = 'configuration:file {what : export or import} {tenant : id of the company} {file? : the file to read} {--as= : email of an admin of this company, in whose name it is done} {--to= : where to write the export} {--apply : apply the rows that are ready}';

    protected $description = 'Write the configuration of a company to a file, or read one into it (Doc 16 FR-13)';

    public function handle(): int
    {
        $what = Scalar::text($this->argument('what'));
        if (! in_array($what, ['export', 'import'], true)) {
            $this->error('Say export or import.');

            return self::INVALID;
        }

        return $this->withinTenant(Scalar::text($this->argument('tenant')), function () use ($what): int {
            $by = User::query()->whereNull('disabled_at')->where('email', Scalar::text($this->option('as')))->first();
            if ($by === null) {
                $this->error('--as has to be the email of somebody who works in this company: every change is made in a name.');

                return self::INVALID;
            }

            return $what === 'export' ? $this->export($by) : $this->import($by);
        });
    }

    private function export(User $by): int
    {
        $file = app(Transfers::class)->export($by);
        $to = Scalar::text($this->option('to')) ?: $file['name'];
        if (file_put_contents($to, $file['json']) === false) {
            $this->error("{$to} cannot be written.");

            return self::FAILURE;
        }
        $this->info("Written: {$to}");

        return self::SUCCESS;
    }

    private function import(User $by): int
    {
        $transfers = app(Transfers::class);
        $path = Scalar::text($this->argument('file'));
        if (! is_file($path)) {
            $this->error("{$path} is not here.");

            return self::INVALID;
        }
        try {
            $id = $transfers->open((string) file_get_contents($path), basename($path), $by);
        } catch (TransferRefused $refused) {
            $this->error($refused->sentence());

            return self::FAILURE;
        }
        $ready = [];
        foreach ($transfers->lines($id) as $group) {
            foreach ($group['rows'] as $row) {
                if ($row['verdict'] !== 'same') {
                    $this->line(sprintf('%-8s %s | %s -> %s%s', $row['verdict'], $row['key'], $row['now'], $row['incoming'], $row['why'] === null ? '' : ' | '.$row['why']));
                }
                if ($row['verdict'] === 'ready') {
                    $ready[] = $row['id'];
                }
            }
        }
        if ($this->option('apply') !== true || $ready === []) {
            $transfers->discard($id);
            $this->info(count($ready).' ready. Nothing was applied.');

            return self::SUCCESS;
        }
        if ($transfers->apply($id, $ready, $by) === 'waiting') {
            $this->warn('This company wants two people for a change like this. It waits on the page.');

            return self::SUCCESS;
        }
        while (! app(ImportRun::class)->go($id, $by, null, 30.0)) {
            // A long list goes on until it is done: nobody waits behind this command.
        }
        $counts = $transfers->one($id)['counts'];
        $this->info(sprintf('%d applied, %d failed, %d not reached.', $counts['applied'], $counts['failed'], $counts['waiting']));

        return $counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
