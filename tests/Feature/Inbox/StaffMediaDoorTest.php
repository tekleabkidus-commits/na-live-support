<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| The staff media door (repair: an agent could not open a customer's
| attachment — the thread answer carried a storage_key and no url).
|
| Doc 07 FR-14 (the thread renders media), Doc 04 T-04 (signed URL, TTL 10
| min, re-issued on demand), Doc 04 SEC-04 (no path for anything but CLEAN,
| for any role), C-10 / Doc 07 EC-01 (missing, foreign and out-of-scope are
| the SAME 404).
|--------------------------------------------------------------------------
*/

/** @return array{0: App\Models\Tenant, 1: string, 2: App\Models\Conversation} one company, one open ticket, projected into the list */
function staffMediaScene(): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    $tenantId = $tenant->identifier();
    runListProjector(inboxSeedEvent('ticket.created', [
        'tenant_id' => $tenantId, 'ticket_id' => $ticket->identifier(),
        'conversation_id' => $conversation->identifier(), 'customer_id' => $ticket->customer_id,
        'source' => 'agent', 'actor_type' => 'agent', 'actor_id' => null,
    ]));

    return [$tenant, $tenantId, $conversation];
}

/** A message carrying media items in the Doc 04 jsonb shape. */
function staffMediaMessage(string $tenantId, string $conversationId, array $items, array $attributes = []): string
{
    $id = (string) Str::uuid7();
    DB::table('messages')->insert(array_merge([
        'id' => $id, 'tenant_id' => $tenantId, 'conversation_id' => $conversationId,
        'direction' => 'in', 'author_type' => 'customer', 'kind' => 'photo', 'body' => null,
        'is_internal' => false,
        'media' => json_encode(array_map(static fn (array $item): array => $item + [
            'source_url' => 'https://fixture.invalid/x', 'mime' => 'image/jpeg', 'bytes' => 1024,
            'width' => null, 'height' => null, 'duration_seconds' => null,
            'thumb_key' => null, 'transcript_ref' => null, 'ocr_ref' => null, 'alt_text' => null,
        ], $items), JSON_THROW_ON_ERROR),
    ], $attributes));

    return $id;
}

/** @return array<string, mixed> the problem body without its per-response trace id */
function staffMediaBody(Illuminate\Testing\TestResponse $response): array
{
    /** @var array<string, mixed> $body */
    $body = json_decode((string) $response->getContent(), true, 8, JSON_THROW_ON_ERROR);
    unset($body['trace_id']);

    return $body;
}

it('the thread answer gives every CLEAN stored item a url that names the staff door — and gives none to a pending or infected item', function (): void {
    [$tenant, $tenantId, $conversation] = staffMediaScene();
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Media Door Thread');

    $messageId = staffMediaMessage($tenantId, $conversation->identifier(), [
        ['kind' => 'photo', 'storage_key' => 't/'.$tenantId.'/door/a.jpg', 'scan_status' => 'clean'],
        ['kind' => 'file', 'storage_key' => null, 'scan_status' => 'pending'],
        ['kind' => 'video', 'storage_key' => null, 'scan_status' => 'infected'],
        ['kind' => 'voice', 'storage_key' => 't/'.$tenantId.'/door/d.ogg', 'scan_status' => 'clean'],
    ]);

    $response = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/thread/'.$conversation->identifier());
    $response->assertOk();

    /** @var array<string, mixed> $message */
    $message = collect($response->json('messages'))->firstWhere('id', $messageId);
    /** @var list<array<string, mixed>> $media */
    $media = $message['media'];

    expect($media[0]['url'] ?? null)->toBe("/inbox/media/{$messageId}/0")
        ->and($media[3]['url'] ?? null)->toBe("/inbox/media/{$messageId}/3")
        ->and(array_key_exists('url', $media[1]))->toBeFalse('a PENDING item was given a url (SEC-04)')
        ->and(array_key_exists('url', $media[2]))->toBeFalse('an INFECTED item was given a url (SEC-04)');
});

it('a CLEAN item opens: the door answers a redirect to a fresh signed link for that file, and the answer is never cached', function (): void {
    [$tenant, $tenantId, $conversation] = staffMediaScene();
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Media Door Opener');

    $key = 't/'.$tenantId.'/door/clean-1.jpg';
    Storage::disk((string) config('media.disk'))->put($key, 'fixture-bytes');
    $messageId = staffMediaMessage($tenantId, $conversation->identifier(), [
        ['kind' => 'photo', 'storage_key' => $key, 'scan_status' => 'clean'],
    ]);

    $response = $this->actingAs($actor, 'staff')->get("https://localhost/inbox/media/{$messageId}/0");

    $response->assertStatus(302);
    expect((string) $response->headers->get('Location'))->toContain($key)
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('SEC-04: pending, infected, a deleted message, a quarantined message and a missing index all answer the SAME 404 as a message that does not exist', function (): void {
    [$tenant, $tenantId, $conversation] = staffMediaScene();
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Media Door Refusals');
    $conversationId = $conversation->identifier();
    $clean = ['kind' => 'photo', 'storage_key' => 't/'.$tenantId.'/door/ok.jpg', 'scan_status' => 'clean'];

    $mixed = staffMediaMessage($tenantId, $conversationId, [
        ['kind' => 'photo', 'storage_key' => null, 'scan_status' => 'pending'],
        // An infected item never has a key in real data; one is planted here
        // so the refusal is proven to come from the SCAN RESULT, not from the
        // missing key.
        ['kind' => 'photo', 'storage_key' => 't/'.$tenantId.'/door/bad.jpg', 'scan_status' => 'infected'],
    ]);
    $deleted = staffMediaMessage($tenantId, $conversationId, [$clean]);
    DB::table('messages')->where('id', $deleted)->update(['deleted_at' => DB::raw('clock_timestamp()')]);
    $quarantined = staffMediaMessage($tenantId, $conversationId, [$clean], ['quarantined' => true]);
    $live = staffMediaMessage($tenantId, $conversationId, [$clean]);

    $missing = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/media/'.Str::uuid7().'/0');
    $missing->assertStatus(404);
    $pattern = staffMediaBody($missing);

    foreach ([
        'pending' => "{$mixed}/0",
        'infected' => "{$mixed}/1",
        'deleted message' => "{$deleted}/0",
        'quarantined message' => "{$quarantined}/0",
        'missing index' => "{$live}/7",
    ] as $case => $path) {
        $response = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/media/'.$path);
        expect($response->getStatusCode())->toBe(404, "{$case} did not answer 404")
            ->and(staffMediaBody($response))->toBe($pattern, "{$case} is distinguishable from a missing message");
    }

    // The positive control: the live clean item on the same scene DOES open,
    // so the 404s above are refusals and not a door that is simply shut.
    $this->actingAs($actor, 'staff')->get("https://localhost/inbox/media/{$live}/0")->assertStatus(302);
});

it('scope (Doc 03): an agent whose scope does not cover the conversation gets the SAME 404 as for a missing message (EC-01/C-10)', function (): void {
    [$tenant, $tenantId, $conversation] = staffMediaScene();
    activateTenant($tenant);
    $messageId = staffMediaMessage($tenantId, $conversation->identifier(), [
        ['kind' => 'photo', 'storage_key' => 't/'.$tenantId.'/door/scoped.jpg', 'scan_status' => 'clean'],
    ]);

    $outsider = grantPermissions(App\Models\User::factory()->create(), ['tickets.view', 'conversations.view'], 'Media Door Outsider');
    DB::table('roles')->where('name', 'Media Door Outsider')->update([
        'scopes' => json_encode(['tickets' => 'Own', 'conversations' => 'Own', 'customers' => 'Own', 'reports' => 'Own'], JSON_THROW_ON_ERROR),
    ]);
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($outsider);

    $missing = $this->actingAs($outsider, 'staff')->getJson('https://localhost/inbox/media/'.Str::uuid7().'/0');
    $outOfScope = $this->actingAs($outsider, 'staff')->getJson("https://localhost/inbox/media/{$messageId}/0");

    $missing->assertStatus(404);
    $outOfScope->assertStatus(404);
    expect(staffMediaBody($outOfScope))->toBe(staffMediaBody($missing));
});

it('C-10: a file of ANOTHER company answers 404, never 403 and never a link', function (): void {
    // Company B owns the file.
    [$tenantB, $tenantBId, $conversationB] = staffMediaScene();
    $foreign = staffMediaMessage($tenantBId, $conversationB->identifier(), [
        ['kind' => 'photo', 'storage_key' => 't/'.$tenantBId.'/door/foreign.jpg', 'scan_status' => 'clean'],
    ]);

    // Company A's agent, with the widest scope A can give.
    [$tenantA] = staffMediaScene();
    activateTenant($tenantA);
    $actor = inboxScopedActor('All', 'Media Door Neighbour');

    $response = $this->actingAs($actor, 'staff')->getJson("https://localhost/inbox/media/{$foreign}/0");

    $response->assertStatus(404);
    expect((string) $response->headers->get('Location'))->toBe('');
});

it('permission (Doc 03): without conversations.view the door is refused before it looks at anything', function (): void {
    [$tenant, $tenantId, $conversation] = staffMediaScene();
    activateTenant($tenant);
    $messageId = staffMediaMessage($tenantId, $conversation->identifier(), [
        ['kind' => 'photo', 'storage_key' => 't/'.$tenantId.'/door/perm.jpg', 'scan_status' => 'clean'],
    ]);

    $noView = grantPermissions(App\Models\User::factory()->create(), ['tickets.view'], 'Media Door No View');

    $this->actingAs($noView, 'staff')->getJson("https://localhost/inbox/media/{$messageId}/0")->assertStatus(403);
});

it('review A/H: asked for a DOWNLOAD, the door signs the link as an attachment with a file name from the stored type — and a plain open stays inline', function (): void {
    [$tenant, $tenantId, $conversation] = staffMediaScene();
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Media Door Downloader');

    $docx = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    $items = [];
    foreach ([['document', $docx], ['document', 'text/plain'], ['photo', 'image/heic'], ['voice', 'audio/ogg'], ['document', 'application/x-unknown-fixture']] as $n => [$kind, $mime]) {
        $key = 't/'.$tenantId.'/door/name-'.$n.'.bin';
        Storage::disk((string) config('media.disk'))->put($key, 'fixture-bytes');
        $items[] = ['kind' => $kind, 'storage_key' => $key, 'scan_status' => 'clean', 'mime' => $mime];
    }
    $messageId = staffMediaMessage($tenantId, $conversation->identifier(), $items);

    $location = function (int $index, string $query = '') use ($actor, $messageId): string {
        $response = $this->actingAs($actor, 'staff')->get("https://localhost/inbox/media/{$messageId}/{$index}{$query}");
        $response->assertStatus(302);

        return rawurldecode((string) $response->headers->get('Location'));
    };

    // Opening (the viewer's <img>/<audio>/<video>): no forced download.
    expect($location(0))->not->toContain('attachment');

    foreach (['docx', 'txt', 'heic', 'ogg', 'bin'] as $index => $extension) {
        $signed = $location($index, '?download=1');
        expect($signed)->toContain('response-content-disposition=attachment')
            ->and($signed)->toMatch('/filename="[a-z]+-[0-9a-f]{8}-'.($index + 1).'\.'.$extension.'"/', "item {$index} got the wrong file name");
    }
});

it('review I: the thread answer carries NO storage key — the page gets the door address and nothing about where the bytes live', function (): void {
    [$tenant, $tenantId, $conversation] = staffMediaScene();
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Media Door No Key');

    $messageId = staffMediaMessage($tenantId, $conversation->identifier(), [
        ['kind' => 'photo', 'storage_key' => 't/'.$tenantId.'/door/k.jpg', 'scan_status' => 'clean', 'thumb_key' => 't/'.$tenantId.'/door/k-thumb.jpg'],
        ['kind' => 'video', 'storage_key' => null, 'scan_status' => 'pending'],
    ]);

    $response = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/thread/'.$conversation->identifier());
    $response->assertOk();

    expect(str_replace('\\/', '/', (string) $response->getContent()))->not->toContain('t/'.$tenantId.'/door/');
    /** @var array<string, mixed> $message */
    $message = collect($response->json('messages'))->firstWhere('id', $messageId);
    foreach ($message['media'] as $item) {
        expect(array_key_exists('storage_key', $item))->toBeFalse()
            ->and(array_key_exists('thumb_key', $item))->toBeFalse();
    }
    expect($message['media'][0]['url'])->toBe("/inbox/media/{$messageId}/0");
});
