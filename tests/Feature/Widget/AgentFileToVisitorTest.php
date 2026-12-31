<?php

declare(strict_types=1);

use App\Domain\Conversations\Files\ReplyFileIntake;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 13 FR-10, FR-16, Doc 04 SEC-01, SEC-04, C-10 — a file that an agent sends reaches the visitor
|--------------------------------------------------------------------------
*/

it('the visitor sees the file with its name and saves it; another visitor of the same site gets 404', function (): void {
    [$tenant, , $key] = widgetFixture();
    resetWidgetClient();
    $session = widgetSession($key);
    Queue::fake();
    [$token, $cookie] = [$session->json('token'), visitorCookieFrom($session)];
    widgetClient($key, $token, $cookie)->postJson('/api/widget/v1/messages', ['client_message_id' => 'cm_1', 'kind' => 'text', 'body' => 'where is my receipt?'])->assertStatus(202);
    drainWebchatInbound();
    bindTenant($tenant);
    $conversation = Conversation::query()->where('external_chat_id', $session->json('visitor_id'))->sole();
    $agent = asTenant($tenant, fn (): User => User::factory()->create());
    bindTenant($tenant);

    $add = static fn (UploadedFile $file): string => app(ReplyFileIntake::class)->store($conversation, $agent, $file, (string) Str::uuid7())[0]->identifier();
    $pdf = "%PDF-1.4\n[FIXTURE] receipt\n%%EOF";
    $files = [$add(UploadedFile::fake()->image('slip.png', 20, 10)), $add(UploadedFile::fake()->createWithContent('ደረሰኝ.pdf', $pdf))];
    app(ComposeOutbound::class)->composeOnce($conversation, 'agent', $agent->identifier(), 'text', 'Here it is', 'fixture-visitor-file', [], $files);
    bindTenant($tenant);
    $sent = Message::query()->where('direction', 'out')->where('kind', '<>', 'text')->orderBy('id')->get();
    expect($sent->pluck('kind')->all())->toBe(['photo', 'document']);

    $page = widgetClient($key, $token, $cookie)->getJson('/api/widget/v1/messages')->assertOk();
    $shown = collect($page->json('data'))->firstWhere('id', $sent[1]->identifier());
    expect($shown['media'][0])->toMatchArray(['kind' => 'document', 'name' => 'ደረሰኝ.pdf', 'scan' => 'clean', 'url' => '/api/widget/v1/media/'.$sent[1]->identifier().'/0'])
        ->and((string) $page->getContent())->not->toContain('storage_key')->not->toContain('upload_id');

    $document = widgetClient($key, $token, $cookie)->get($shown['media'][0]['url'])->assertOk();
    expect($document->streamedContent())->toBe($pdf)
        ->and((string) $document->headers->get('Content-Disposition'))->toStartWith('attachment;')->toContain(rawurlencode('ደረሰኝ.pdf'));
    $photo = widgetClient($key, $token, $cookie)->get('/api/widget/v1/media/'.$sent[0]->identifier().'/0')->assertOk();
    expect($photo->headers->get('Content-Type'))->toBe('image/png')->and($photo->headers->get('Content-Disposition'))->toBeNull();

    // SEC-04: a file that is not known to be clean has no address, and the door gives nothing.
    bindTenant($tenant);
    DB::table('messages')->where('id', $sent[0]->identifier())->update(['media' => json_encode([['scan_status' => 'pending'] + $sent[0]->media[0]], JSON_THROW_ON_ERROR)]);
    $page = widgetClient($key, $token, $cookie)->getJson('/api/widget/v1/messages')->assertOk();
    expect(collect($page->json('data'))->firstWhere('id', $sent[0]->identifier())['media'][0]['url'])->toBeNull();
    widgetClient($key, $token, $cookie)->get('/api/widget/v1/media/'.$sent[0]->identifier().'/0')->assertNotFound();

    $other = widgetSession($key);
    widgetClient($key, $other->json('token'), visitorCookieFrom($other))->get($shown['media'][0]['url'])->assertNotFound();
});
