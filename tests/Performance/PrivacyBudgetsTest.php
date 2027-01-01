<?php

declare(strict_types=1);

use App\Jobs\Privacy\RunErasure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Feature/Privacy/PrivacySupport.php';

/*
| Doc 17 NFR-04: a customer with 10,000 messages: the package within 10 minutes, the erasure
| within 60, with progress on the way. Held here to a tenth of that.
*/

it('NFR-04: 10,000 messages are packed and erased well inside their budgets', function (): void {
    Storage::fake(config()->string('media.disk'));
    [$tenant, $asks, $decides] = erasureCompany();
    try {
        $subject = subjectWithEverything($tenant, $asks);
        DB::connection('pgsql_platform')->insert("
            INSERT INTO messages (id, tenant_id, conversation_id, direction, author_type, kind, body, delivery_state, created_at)
            SELECT gen_random_uuid(), ?, ?, CASE WHEN n % 2 = 0 THEN 'in' ELSE 'out' END, CASE WHEN n % 2 = 0 THEN 'customer' ELSE 'agent' END, 'text', repeat('word ', 20) || n, CASE WHEN n % 2 = 0 THEN NULL ELSE 'delivered' END,
                   '2026-06-10 09:00:00+00'::timestamptz + n * interval '1 minute' FROM generate_series(1, 10000) n", [$tenant->identifier(), $subject['conversation']]);

        $start = microtime(true);
        $id = auditDoor($tenant, $asks, 'POST', 'privacy/exports', ['customer_id' => $subject['customer']])->assertStatus(202)->json('id');
        $export = microtime(true) - $start;
        expect(json_decode((string) DB::table('subject_exports')->where('id', $id)->value('counts'), true)['messages'])->toBe(10_003);

        $start = microtime(true);
        $request = eraseNow($tenant, $asks, $decides, $subject['customer']);
        $erasure = microtime(true) - $start;
        expect($request->status)->toBe('completed')->and(DB::table('erasure_stages')->where('stage', 'messages')->value('erased'))->toBeGreaterThan(10_000);

        fwrite(STDERR, sprintf("\n  [privacy] 10,000 messages: package %.1f s, %d MB at most; erasure %.1f s\n", $export, intdiv(memory_get_peak_usage(true), 1 << 20), $erasure));
        expect($export)->toBeLessThan(60.0)->and($erasure)->toBeLessThan(360.0);
    } finally {
        Queue::fake([RunErasure::class]);
        cleanupTenants([$tenant->identifier()]);
    }
});
