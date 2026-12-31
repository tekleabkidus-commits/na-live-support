<?php

declare(strict_types=1);
// compose N replies in one chat, one each GAP ms, as a person of staff
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
[$_, $tenant, $chat, $n, $gap, $tag] = $argv;
app(App\Support\Tenancy\TenantContext::class)->bind($tenant, App\Support\Tenancy\ResolutionSource::Console);
app(App\Support\Tenancy\RlsSession::class)->set($tenant);
$c = App\Models\Conversation::query()->where('external_chat_id', $chat)->firstOrFail();
$u = App\Models\User::query()->firstOrFail();
for ($i = 1; $i <= (int) $n; $i++) {
    $t = hrtime(true);
    app(App\Domain\Conversations\Outbound\ComposeOutbound::class)->compose($c, 'agent', $u->identifier(), 'text', sprintf('[FIXTURE] %s r%03d', $tag, $i));
    usleep(max(0, (int) ((int) $gap * 1000 - (hrtime(true) - $t) / 1000)));
}
echo "composed $n\n";
