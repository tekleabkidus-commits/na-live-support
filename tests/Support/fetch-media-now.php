<?php

declare(strict_types=1);

/*
 * A media worker in the middle of its work, for the test that kills it hard (Doc 04 FR-10 step 5):
 *
 *   php fetch-media-now.php <tenant> <message>
 *
 * It takes the item as the queue worker does, fetches the real file, says "scanning" and never comes back.
 */

use App\Domain\Conversations\Media\MediaScanner;
use App\Jobs\Conversations\FetchInboundMedia;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../bootstrap.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $tenantId, $messageId] = $argv;
app(TenantContext::class)->bind($tenantId, ResolutionSource::Console);
app(RlsSession::class)->set($tenantId);
app()->instance(MediaScanner::class, new class implements MediaScanner
{
    public function scan($stream): array
    {
        echo 'scanning';
        sleep(3600);
        exit(1);
    }

    public function maxBytes(): ?int
    {
        return null;
    }
});
app()->call([new FetchInboundMedia($messageId, 0), 'handle']);
