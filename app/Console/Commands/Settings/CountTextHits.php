<?php

declare(strict_types=1);

namespace App\Console\Commands\Settings;

use App\Domain\Translations\TextHits;
use Illuminate\Console\Command;

/** Doc 16 US-07: writes down which texts were reached and which were missing, and lets old counts go. */
final class CountTextHits extends Command
{
    use EachCompany;

    protected $signature = 'translations:count-hits {--forget : also delete counts older than 60 days}';

    protected $description = 'Write the counters of reached and missing texts to their table (Doc 16 T-03)';

    public function handle(TextHits $hits): int
    {
        return $this->eachCompany(function () use ($hits): void {
            $hits->write();
            if ($this->option('forget') === true) {
                $hits->forgetOld();
            }
        });
    }
}
