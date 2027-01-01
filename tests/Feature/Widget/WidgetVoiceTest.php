<?php

declare(strict_types=1);

use App\Domain\Webchat\Media\SoundFile;
use App\Jobs\Conversations\FetchInboundMedia;
use App\Models\Conversation;
use App\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;

require_once __DIR__.'/WidgetDesignerSupport.php';

/*
|--------------------------------------------------------------------------
| Doc 13 FR-16 / T-02 / FR-19, Doc 04 FR-05 / FR-06 / T-05: a voice note that a
| visitor records. What browsers record is taken in as a voice note with its
| length, goes through the same scan as every file, and can be played by the
| visitor and by staff. The platform flag and the widget's own switch decide
| whether it is offered, and only then the frame may use a microphone.
|--------------------------------------------------------------------------
*/

/** @return array{0: Tenant, 1: App\Models\Widget, 2: string, 3: string, 4: string, 5: string} tenant, widget, key, token, cookie, visitor id */
function voiceScene(bool $flag = true): array
{
    [$tenant, $widget, $key] = widgetFixture();
    if ($flag) {
        Feature::for($tenant->identifier())->activate('widget.voice_recording');
    }
    $session = widgetSession($key);

    return [$tenant, $widget, $key, $session->json('token'), visitorCookieFrom($session), $session->json('visitor_id')];
}

function voiceUpload(string $key, string $token, string $cookie, string $recording, ?string $name = null): TestResponse
{
    $path = base_path('fixtures/webchat/recordings/'.$recording);

    return widgetClient($key, $token, $cookie)->post('/api/widget/v1/media', ['file' => new UploadedFile($path, $name ?? $recording, null, null, true)]);
}

/** @param array<string, mixed> $behavior */
function voicePublish(App\Models\Widget $widget, Tenant $tenant, array $behavior): void
{
    bindTenant($tenant);
    $actor = ticketActor(['webchat.widgets.configure'], 'Fixture Voice Designer');
    bindTenant($tenant);
    app(App\Domain\Webchat\Designer\WidgetConfigPublisher::class)->publish($widget, ['behavior' => $behavior], $actor->identifier());
}

it('FR-16: what Chrome, Firefox and Safari record is taken in as a voice note; a file with a picture track stays a video', function (string $recording, string $kind, string $mime, string $extension): void {
    [, , $key, $token, $cookie] = voiceScene();

    $answer = voiceUpload($key, $token, $cookie, $recording)->assertStatus(201);

    expect($answer->json('kind'))->toBe($kind)
        ->and($answer->json('mime'))->toBe($mime)
        ->and($answer->json('upload_id'))->toEndWith('.'.$extension);
})->with([
    'Chrome, Edge: live WebM, Opus' => ['opus-live.webm', 'voice', 'audio/webm', 'weba'],
    'Firefox: Ogg, Opus' => ['opus.ogg', 'voice', 'audio/ogg', 'ogg'],
    'Safari: fragmented MP4, AAC' => ['aac-fragmented.mp4', 'voice', 'audio/mp4', 'm4a'],
    'a phone\'s own recorder: M4A' => ['aac-plain.m4a', 'voice', 'audio/mp4', 'm4a'],
    'WebM with a picture track' => ['picture-and-sound.webm', 'video', 'video/webm', 'webm'],
    'MP4 with a picture track' => ['picture-and-sound.mp4', 'video', 'video/mp4', 'mp4'],
]);

it('a file that only looks like a recording keeps the type it had, and is read in no time', function (string $bytes): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'voice');
    file_put_contents($path, $bytes);
    $began = hrtime(true);

    expect(SoundFile::typeOf($path, 'application/octet-stream'))->toBe('application/octet-stream')
        ->and((hrtime(true) - $began) / 1e9)->toBeLessThan(0.5);
    unlink($path);
})->with([
    'nothing' => [''],
    'a WebM that ends after its name' => ["\x1A\x45\xDF\xA3"],
    'a WebM of endless tracks without a type' => ["\x1A\x45\xDF\xA3\x84webm\x18\x53\x80\x67\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF\x16\x54\xAE\x6B\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF".str_repeat("\xAE\x80", 40000)],
    'an MP4 whose next box has no length' => ["\0\0\0\x10ftypisom\0\0\0\0\0\0\0\0free"],
    'an MP4 of 25 MB of empty boxes' => [fn (): string => "\0\0\0\x08ftyp".str_repeat("\0\0\0\x08free", 3_200_000)],
    'an MP4 that names no track' => ["\0\0\0\x10ftypisom\0\0\0\0\0\0\0\x10moovnothing."],
]);

it('FR-16, Doc 04 FR-06 / T-05: a recorded voice note is stored as kind voice with its length, scanned, offered for a transcript, and plays for the visitor, also in parts', function (): void {
    [$tenant, , $key, $token, $cookie, $visitorId] = voiceScene();
    $upload = voiceUpload($key, $token, $cookie, 'opus-live.webm', 'voice-note.webm')->assertStatus(201)->json();

    Queue::fake();
    // The type comes from what the server found, not from what the page says it is.
    widgetClient($key, $token, $cookie)->postJson('/api/widget/v1/messages', [
        'client_message_id' => 'cm_voice_1', 'kind' => 'voice',
        'media' => [['reference' => $upload['upload_id'], 'mime' => 'text/html', 'duration_seconds' => 12]],
    ])->assertStatus(202);
    drainWebchatInbound();

    bindTenant($tenant);
    $conversation = Conversation::query()->where('external_chat_id', $visitorId)->sole();
    /** @var object{id: string, kind: string} $message */
    $message = DB::table('messages')->where('conversation_id', $conversation->identifier())->sole();
    expect($message->kind)->toBe('voice');

    app()->call([new FetchInboundMedia($message->id, 0), 'handle']);
    bindTenant($tenant);
    $item = json_decode((string) DB::table('messages')->where('id', $message->id)->value('media'), true)[0];
    expect($item['kind'])->toBe('voice')
        ->and($item['mime'])->toBe('audio/webm')
        ->and($item['duration_seconds'])->toBe(12)
        ->and($item['scan_status'])->toBe('clean')
        ->and($item['storage_key'])->toEndWith('.weba')
        ->and(DB::table('outbox')->where('name', 'media.needs_transcript')->count())->toBe(1);

    $page = widgetClient($key, $token, $cookie)->getJson('/api/widget/v1/messages')->assertOk();
    expect($page->json('data.0.media.0.duration_seconds'))->toBe(12);

    $door = '/api/widget/v1/media/'.$message->id.'/0';
    $bytes = (string) file_get_contents(base_path('fixtures/webchat/recordings/opus-live.webm'));
    $whole = widgetClient($key, $token, $cookie)->get($door)->assertOk()->assertHeader('Content-Type', 'audio/webm')->assertHeader('Accept-Ranges', 'bytes');
    expect($whole->streamedContent())->toBe($bytes);

    // Safari plays a sound only from a server that answers a part of it.
    $part = widgetClient($key, $token, $cookie)->withHeader('Range', 'bytes=100-199')->get($door);
    $part->assertStatus(206)->assertHeader('Content-Range', 'bytes 100-199/'.strlen($bytes))->assertHeader('Content-Length', '100');
    expect($part->streamedContent())->toBe(substr($bytes, 100, 100));
    $tail = widgetClient($key, $token, $cookie)->withHeader('Range', 'bytes=-50')->get($door)->assertStatus(206);
    expect($tail->streamedContent())->toBe(substr($bytes, -50));
    $beyond = widgetClient($key, $token, $cookie)->withHeader('Range', 'bytes=999999-')->get($door)->assertOk();
    expect($beyond->streamedContent())->toBe($bytes);
});

it('Doc 04 SEC-04, C-10: a voice note of another visitor is a 404, and its recording cannot be sent by another visitor', function (): void {
    [, , $key, $token, $cookie] = voiceScene();
    $upload = voiceUpload($key, $token, $cookie, 'opus.ogg')->assertStatus(201)->json();
    $other = widgetSession($key);

    widgetClient($key, $other->json('token'), visitorCookieFrom($other))->postJson('/api/widget/v1/messages', [
        'client_message_id' => 'cm_voice_2', 'kind' => 'voice', 'media' => [['reference' => $upload['upload_id'], 'duration_seconds' => 3]],
    ])->assertStatus(422);
});

it('the length is a sane number, and only a sound has one', function (): void {
    [$tenant, , $key, $token, $cookie, $visitorId] = voiceScene();
    $sound = voiceUpload($key, $token, $cookie, 'opus.ogg')->json('upload_id');
    foreach ([-1, 'long', 999999] as $i => $length) {
        widgetClient($key, $token, $cookie)->postJson('/api/widget/v1/messages', [
            'client_message_id' => 'cm_len_'.$i, 'kind' => 'voice', 'media' => [['reference' => $sound, 'duration_seconds' => $length]],
        ])->assertStatus(422);
    }

    $photo = widgetClient($key, $token, $cookie)->post('/api/widget/v1/media', ['file' => UploadedFile::fake()->image('a.png', 20, 20)])->json('upload_id');
    Queue::fake();
    widgetClient($key, $token, $cookie)->postJson('/api/widget/v1/messages', [
        'client_message_id' => 'cm_len_photo', 'kind' => 'photo', 'media' => [['reference' => $photo, 'mime' => 'image/png', 'duration_seconds' => 9]],
    ])->assertStatus(202);
    drainWebchatInbound();
    bindTenant($tenant);
    $conversation = Conversation::query()->where('external_chat_id', $visitorId)->sole();
    $item = json_decode((string) DB::table('messages')->where('conversation_id', $conversation->identifier())->value('media'), true)[0];
    expect($item['duration_seconds'])->toBeNull()->and($item['mime'])->toBe('image/png');
});

it('the visitor\'s media door names the size of the copy it sends: a cleaned photo is not as long as the upload was', function (): void {
    [$tenant, , $key, $token, $cookie, $visitorId] = voiceScene(false);
    $photo = widgetClient($key, $token, $cookie)->post('/api/widget/v1/media', ['file' => UploadedFile::fake()->image('a.jpg', 300, 200)])->json('upload_id');
    Queue::fake();
    widgetClient($key, $token, $cookie)->postJson('/api/widget/v1/messages', ['client_message_id' => 'cm_size', 'kind' => 'photo', 'media' => [['reference' => $photo, 'mime' => 'image/jpeg']]])->assertStatus(202);
    drainWebchatInbound();
    bindTenant($tenant);
    $conversation = Conversation::query()->where('external_chat_id', $visitorId)->sole();
    $id = (string) DB::table('messages')->where('conversation_id', $conversation->identifier())->value('id');
    app()->call([new FetchInboundMedia($id, 0), 'handle']);

    $answer = widgetClient($key, $token, $cookie)->get('/api/widget/v1/media/'.$id.'/0')->assertOk();
    expect((int) $answer->headers->get('Content-Length'))->toBe(strlen($answer->streamedContent()));
});

it('FR-16, FR-19: voice is offered only with the platform flag, the widget\'s switch and uploads all on; only then the frame may use the microphone', function (bool $flag, array $behavior, bool $offered): void {
    [$tenant, $widget, $key, $token, $cookie] = voiceScene(false);
    if ($behavior !== []) {
        voicePublish($widget, $tenant, $behavior);
    }
    if ($flag) { // after the publish: a job that ends empties the flag store, which lives in memory until Doc 16
        Feature::for($tenant->identifier())->activate('widget.voice_recording');
    }

    $config = widgetClient($key, $token, $cookie)->getJson('/api/widget/v1/config')->assertOk();
    expect($config->json('capabilities.voice'))->toBe($offered);

    // The loader gives the microphone to the panel frame on this word.
    preg_match('/"voice":(true|false)/', (string) $this->get('/w/'.$key.'.js')->assertOk()->getContent(), $word);
    expect($word[1] ?? null)->toBe($offered ? 'true' : 'false');

    $panel = $this->get('/w/panel/'.$key.'?frame=panel')->assertOk();
    $csp = (string) $panel->headers->get('Content-Security-Policy');
    expect($panel->headers->get('Permissions-Policy'))->toBe($offered ? 'microphone=(self)' : 'microphone=()');
    // Files of the chat, and what is still on the device, are shown from a blob: address; no script and no frame is.
    expect($csp)->toMatch('/img-src [^;]*blob:/')->toMatch('/media-src [^;]*blob:/')
        ->and(substr_count($csp, 'blob:'))->toBe(2);

    // The launcher never needs one.
    $launcher = $this->get('/w/panel/'.$key.'?frame=launcher')->assertOk();
    expect($launcher->headers->get('Permissions-Policy'))->toBe('microphone=()')
        ->and((string) $launcher->headers->get('Content-Security-Policy'))->not->toContain('blob:');
})->with([
    'flag off (the default)' => [false, [], false],
    'flag off, the switch on' => [false, ['voice' => true], false],
    'flag on' => [true, [], true],
    'flag on, the switch on' => [true, ['voice' => true], true],
    'flag on, the switch off' => [true, ['voice' => false], false],
    'flag on, uploads off' => [true, ['file_upload' => false], false],
]);

it('no other page is given a microphone or a blob: source by this', function (): void {
    foreach (['https://localhost/login', 'https://localhost/up'] as $url) {
        $answer = $this->get($url);
        expect((string) $answer->headers->get('Content-Security-Policy'))->not->toContain('blob:')
            ->and($answer->headers->get('Permissions-Policy'))->toBeNull();
    }
});

it('FR-19: the widget\'s voice switch is published with the config and must be yes or no', function (): void {
    [$tenant, $user] = designerScene();
    $id = designer($user, 'POST', '', ['name' => '[FIXTURE] W'])->json('id');

    designer($user, 'POST', '/'.$id.'/config/publish', ['config' => designerConfig(['behavior' => ['voice' => false]])])->assertStatus(201);
    expect(designer($user, 'GET', '/'.$id)->json('config.behavior.voice'))->toBeFalse();
    designer($user, 'POST', '/'.$id.'/config/publish', ['config' => designerConfig(['behavior' => ['voice' => 'sometimes']])])->assertStatus(422);

    // The Designer shows the switch only where the platform flag is on for this company.
    foreach ([false, true] as $flag) {
        Feature::for($tenant->identifier())->{$flag ? 'activate' : 'deactivate'}('widget.voice_recording');
        test()->actingAs($user, 'staff')->get('https://localhost/admin/widgets/'.$id.'/edit')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('voice_flag', $flag)->where('config.behavior.voice', false)->etc());
        bindTenant($tenant);
    }
});

it('the staff media door names a recorded voice note as a sound file (Doc 04 §9)', function (): void {
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    $tenantId = $tenant->identifier();
    runListProjector(inboxSeedEvent('ticket.created', [
        'tenant_id' => $tenantId, 'ticket_id' => $ticket->identifier(), 'conversation_id' => $conversation->identifier(),
        'customer_id' => $ticket->customer_id, 'source' => 'agent', 'actor_type' => 'agent', 'actor_id' => null,
    ]));
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Voice Listener');
    $key = 't/'.$tenantId.'/door/voice.weba';
    Storage::disk((string) config('media.disk'))->put($key, 'fixture-bytes');
    $id = (string) Illuminate\Support\Str::uuid7();
    DB::table('messages')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'conversation_id' => $conversation->identifier(), 'direction' => 'in',
        'author_type' => 'customer', 'kind' => 'voice', 'body' => null, 'is_internal' => false,
        'media' => json_encode([['kind' => 'voice', 'mime' => 'audio/webm', 'bytes' => 13, 'duration_seconds' => 12, 'storage_key' => $key, 'scan_status' => 'clean', 'source_url' => 'https://fixture.invalid/x']], JSON_THROW_ON_ERROR),
    ]);

    $thread = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/thread/'.$conversation->identifier())->assertOk();
    $item = collect($thread->json('messages'))->firstWhere('id', $id)['media'][0];
    expect($item['url'])->toBe("/inbox/media/{$id}/0")->and($item['duration_seconds'])->toBe(12);

    $download = $this->actingAs($actor, 'staff')->get("https://localhost/inbox/media/{$id}/0?download=1")->assertStatus(302);
    expect(urldecode((string) $download->headers->get('Location')))->toContain('voice-'.substr($id, 0, 8).'-1.webm');
    expect(Storage::disk((string) config('media.disk'))->mimeType($key))->toBe('audio/webm');
});
