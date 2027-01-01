<?php

declare(strict_types=1);

use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../Kb/KbSceneHelpers.php';

/** A published article through the real doors. @return array{article_id: string, variant_id: string, version_id: string} */
function customerPageArticle(array $s, string $title = '[FIXTURE] Withdrawal times', string $audience = 'public'): array
{
    $a = kbArticle($s, $title, $audience);

    return $a + ['version_id' => customerPagePublish($s, $a['variant_id'])];
}

function customerPagePublish(array $s, string $variantId, ?array $blocks = null): string
{
    $url = 'https://localhost/admin/kb/variants/'.$variantId;
    if ($blocks !== null) {
        test()->actingAs($s['admin'], 'staff')->putJson($url.'/working-copy', ['content' => ['blocks' => $blocks]])->assertOk();
        bindTenant($s['tenant']);
    }
    $published = test()->actingAs($s['admin'], 'staff')->postJson($url.'/publish')->assertOk();
    bindTenant($s['tenant']);

    return (string) $published->json('version_id');
}

/** Opens an address as a customer's phone does: no session, no company bound, nothing left from the scene. */
function customerOpens(string $path, array $headers = []): TestResponse
{
    app('auth')->forgetGuards();
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();

    return test()->withHeaders($headers + ['User-Agent' => 'Mozilla/5.0 (Linux; Android 13) Mobile'])->get('https://localhost'.$path);
}
