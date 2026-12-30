<?php

declare(strict_types=1);

/*
| A merge of two profiles by another process: php tests/Support/merge-now.php <tenant> <survivor> <merged> <actor>
| Prints "merged" or the class of what refused it.
*/

require __DIR__.'/../bootstrap.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

app(App\Support\Tenancy\TenantContext::class)->bind($argv[1], App\Support\Tenancy\ResolutionSource::Console);
app(App\Support\Tenancy\RlsSession::class)->set($argv[1]);
try {
    app(App\Domain\Customers\Merge\CustomerMerge::class)->execute($argv[2], $argv[3], [], 'fixture: the second one', $argv[4]);
    echo 'merged';
} catch (Throwable $e) {
    echo $e::class.': '.$e->getMessage();
}
