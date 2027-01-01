<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\AdapterError;
use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\DeliverableKind;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Adapters\SendResult;
use App\Domain\Conversations\Files\FileGone;
use App\Domain\Conversations\Files\FileTypes;
use App\Domain\Conversations\Files\PhotoDetails;
use App\Domain\Conversations\Files\ReplyFiles;
use App\Domain\Conversations\Media\ClamdClient;
use App\Domain\Conversations\Media\MediaScanner;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageUpload;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Adapters\FakeChannelAdapter;

/*
|--------------------------------------------------------------------------
| Doc 07 FR-18, Doc 04 T-04, SEC-04, FR-12, FR-15, T-03 — an agent sends files (ADR 0083)
|--------------------------------------------------------------------------
| The real doors, the real scanner (clamd) and the real store (MinIO); the channel is the fake adapter.
*/

const REPLY_FILES_EICAR = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';

/** @param list<string> $mediaTypes @return array{0: Tenant, 1: Conversation, 2: User, 3: FakeChannelAdapter} */
function replyFilesScene(array $mediaTypes = ['photo', 'document'], int $maxText = 4096): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    runListProjector(inboxSeedEvent('ticket.created', [
        'tenant_id' => $tenant->identifier(), 'ticket_id' => $ticket->identifier(),
        'conversation_id' => $conversation->identifier(), 'customer_id' => $ticket->customer_id,
        'source' => 'agent', 'actor_type' => 'agent', 'actor_id' => null,
    ]));
    activateTenant($tenant);
    $adapter = new FakeChannelAdapter(new Capabilities($maxText, $mediaTypes, false, false, false, false, ReplyWindow::none()));
    app(AdapterRegistry::class)->register('fakechan', $adapter, 'webchat-in', 'webchat-out');
    bindTenant($tenant);
    $agent = asTenant($tenant, fn (): User => grantAllPermissions(User::factory()->create()));
    bindTenant($tenant);

    return [$tenant, $conversation, $agent, $adapter];
}

function addFile(User $agent, Conversation $conversation, UploadedFile $file, ?string $key = null): TestResponse
{
    $tenantId = (string) $conversation->getAttribute('tenant_id');
    $answer = test()->actingAs($agent, 'staff')->post(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/files',
        ['file' => $file, 'upload_key' => $key ?? (string) Str::uuid7()],
        ['Accept' => 'application/json'],
    );
    bindTenant($tenantId);

    return $answer;
}

/** @param array<string, mixed> $input */
function sendReply(User $agent, Conversation $conversation, array $input): TestResponse
{
    $tenantId = (string) $conversation->getAttribute('tenant_id');
    $answer = test()->actingAs($agent, 'staff')->postJson('https://localhost/inbox/thread/'.$conversation->identifier().'/reply', $input);
    bindTenant($tenantId);

    return $answer;
}

function pdfFile(string $name = 'receipt.pdf', string $content = '[FIXTURE] receipt'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n".$content."\n%%EOF");
}

/** A JPEG of 30 x 20 that holds nothing but the picture: the comment of PHP's own library is cut out. */
function bareJpeg(): string
{
    ob_start();
    imagejpeg(imagecreatetruecolor(30, 20), null, 90);

    return (string) preg_replace('/\xFF\xFE..CREATOR[^\xFF]*/s', '', (string) ob_get_clean(), 1);
}

/** @return list<Message> what the chat holds for the customer, in the order it is shown */
function outgoing(Conversation $conversation): array
{
    return Message::query()->where('conversation_id', $conversation->identifier())->where('direction', 'out')
        ->orderBy('created_at')->orderBy('id')->get()->all();
}

function storedUnder(Conversation $conversation): int
{
    return count(Storage::disk('media')->allFiles('t/'.$conversation->getAttribute('tenant_id').'/conversations/'.$conversation->identifier()));
}

it('a clean file is stored under the company and waits in the reply box; the same upload again is the same file', function (): void {
    [, $conversation, $agent] = replyFilesScene();
    $key = (string) Str::uuid7();

    $first = addFile($agent, $conversation, pdfFile('ደረሰኝ 14.pdf'), $key)->assertStatus(201);
    $again = addFile($agent, $conversation, pdfFile('ደረሰኝ 14.pdf'), $key)->assertStatus(201);

    expect($again->json('id'))->toBe($first->json('id'))
        ->and($first->json())->toBe(['id' => $first->json('id'), 'key' => $key, 'name' => 'ደረሰኝ 14.pdf', 'kind' => 'document', 'mime' => 'application/pdf', 'bytes' => pdfFile()->getSize()])
        ->and(storedUnder($conversation))->toBe(1)
        ->and(DB::table('audit_log')->where('action_key', 'conversation.file_uploaded')->count())->toBe(1);

    $box = $this->actingAs($agent, 'staff')->getJson('https://localhost/inbox/thread/'.$conversation->identifier().'/files')->assertOk();
    expect($box->json('files.*.id'))->toBe([$first->json('id')])
        ->and($box->json('most'))->toBe(10)
        ->and((string) $box->getContent())->not->toContain('storage_key')->not->toContain('conversations/');
});

it('SEC-04: an infected file is refused, and nothing of it is kept; the refusal is on record', function (): void {
    [, $conversation, $agent] = replyFilesScene();

    addFile($agent, $conversation, UploadedFile::fake()->createWithContent('list.txt', REPLY_FILES_EICAR))
        ->assertStatus(422)->assertJsonPath('code', 'file_refused')->assertJsonPath('refusal_code', 'infected');

    expect(MessageUpload::query()->count())->toBe(0)
        ->and(storedUnder($conversation))->toBe(0)
        ->and(DB::table('audit_log')->where('action_key', 'conversation.file_blocked')->count())->toBe(1);
});

it('EC-11: when the scanner does not answer, the file is not taken — never "clean" by default', function (): void {
    [, $conversation, $agent] = replyFilesScene();
    app()->bind(MediaScanner::class, fn (): ClamdClient => new ClamdClient('127.0.0.1', 59998, 1));

    addFile($agent, $conversation, pdfFile())->assertStatus(503)->assertJsonPath('refusal_code', 'not_checked');

    expect(MessageUpload::query()->count())->toBe(0)->and(storedUnder($conversation))->toBe(0);
});

it('what the bytes are decides, not the name; a file over the limit is refused with the limit', function (): void {
    [, $conversation, $agent] = replyFilesScene();

    addFile($agent, $conversation, UploadedFile::fake()->createWithContent('photo.jpg', '<!DOCTYPE html><html><body><script>1</script></body></html>'))
        ->assertStatus(422)->assertJsonPath('refusal_code', 'unsupported');
    addFile($agent, $conversation, UploadedFile::fake()->createWithContent('broken.png', substr((string) UploadedFile::fake()->image('x.png', 20, 10)->getContent(), 0, 40)))
        ->assertStatus(422)->assertJsonPath('refusal_code', 'unreadable');

    app(SettingsRepository::class)->set('media.max_mb', 1, tenantSurface: false);
    addFile($agent, $conversation, UploadedFile::fake()->createWithContent('big.pdf', "%PDF-1.4\n".str_repeat('x', 1024 * 1024)))
        ->assertStatus(413)->assertJsonPath('refusal_code', 'too_large')->assertJsonPath('max_bytes', 1024 * 1024);

    expect(storedUnder($conversation))->toBe(0);
});

it('FR-09: a channel that carries no files says so, and a channel without documents refuses one', function (array $kinds, string $file, int $status): void {
    [, $conversation, $agent] = replyFilesScene($kinds);
    $given = $file === 'pdf' ? pdfFile() : UploadedFile::fake()->image('slip.png', 20, 10);

    addFile($agent, $conversation, $given)->assertStatus($status);
})->with([
    'text only' => [[], 'pdf', 422],
    'photos only, a document' => [['photo'], 'pdf', 422],
    'photos only, a photo' => [['photo'], 'png', 201],
]);

it('C-10: another company, a chat out of scope and another person\'s file are the same 404; without tickets.reply it is 403', function (): void {
    [$tenant, $conversation, $agent] = replyFilesScene();
    $mine = addFile($agent, $conversation, pdfFile())->json('id');
    $files = 'https://localhost/inbox/thread/'.$conversation->identifier().'/files';

    $colleague = asTenant($tenant, fn (): User => grantAllPermissions(User::factory()->create()));
    $this->actingAs($colleague, 'staff')->getJson($files)->assertOk()->assertJsonPath('files', []);
    $this->actingAs($colleague, 'staff')->getJson($files.'/'.$mine)->assertNotFound();
    $this->actingAs($colleague, 'staff')->deleteJson($files.'/'.$mine)->assertNotFound();
    sendReply($colleague, $conversation, ['files' => [$mine]])->assertStatus(422)->assertJsonPath('code', 'file_gone');

    $reader = asTenant($tenant, fn (): User => grantPermissions(User::factory()->create(), ['tickets.view', 'conversations.view'], 'Fixture Reader'));
    addFile($reader, $conversation, pdfFile())->assertForbidden();

    $outside = asTenant($tenant, function (): User {
        $user = inboxScopedActor('Own', 'Fixture Own Files');
        $user->role->forceFill(['permissions' => ['tickets.view', 'conversations.view', 'tickets.reply']])->save();

        return $user;
    });
    addFile($outside, $conversation, pdfFile())->assertNotFound();

    // The same agent, another chat: the file of one customer never goes to another one.
    $otherChat = anotherConversation($tenant->identifier());
    expect(app(ReplyFiles::class)->find($otherChat, $agent, $mine))->toBeNull()
        ->and(fn () => app(ReplyFiles::class)->take($otherChat, $agent->identifier(), [$mine]))->toThrow(FileGone::class);

    [$otherTenant] = ticketFixture('open');
    activateTenant($otherTenant);
    $stranger = asTenant($otherTenant, fn (): User => grantAllPermissions(User::factory()->create()));
    $this->actingAs($stranger, 'staff')->getJson($files)->assertNotFound();

    bindTenant($tenant);
    expect(MessageUpload::query()->count())->toBe(1)->and(outgoing($conversation))->toBe([]);
});

it('FR-12, FR-15, T-03: one send with a text and two files is two messages in order; the same send again adds nothing', function (): void {
    [, $conversation, $agent, $adapter] = replyFilesScene();
    $photo = addFile($agent, $conversation, UploadedFile::fake()->image('slip.png', 40, 30))->json('id');
    $pdf = addFile($agent, $conversation, pdfFile())->json('id');
    $send = ['body' => 'Here is your receipt', 'files' => [$photo, $pdf], 'idempotency_key' => 'fixture-files-1'];

    $first = sendReply($agent, $conversation, $send)->assertStatus(201)->assertJsonPath('replayed', false);
    sendReply($agent, $conversation, $send)->assertStatus(201)->assertJsonPath('replayed', true)->assertJsonPath('message_id', $first->json('message_id'));
    sendReply($agent, $conversation, ['files' => [$pdf]] + $send)->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused');
    sendReply($agent, $conversation, ['body' => 'Another text'] + $send)->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused');
    sendReply($agent, $conversation, ['body' => 'A next text'])->assertStatus(201);

    [$one, $two, $three] = outgoing($conversation);
    expect(outgoing($conversation))->toHaveCount(3)
        ->and([$one->kind, $one->body, $two->kind, $two->body])->toBe(['photo', 'Here is your receipt', 'document', null])
        ->and($two->media[0]['name'])->toBe('receipt.pdf')
        ->and($one->client_idempotency_key)->toBe('fixture-files-1')
        ->and($two->client_idempotency_key)->not->toBeNull()->not->toBe('fixture-files-1')
        ->and(DB::table('outbox')->where('name', 'message.queued')->count())->toBe(3);

    foreach (range(1, 3) as $cycle) {
        app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC'));
    }
    expect(array_map(fn ($message) => $message->payload->kind, $adapter->sent))->toBe([DeliverableKind::Photo, DeliverableKind::Document, DeliverableKind::Text])
        ->and($adapter->sent[1]->payload->media[0]->fileName)->toBe('receipt.pdf')
        ->and($adapter->sent[0]->payload->body)->toBe('Here is your receipt')
        ->and($three->refresh()->delivery_state)->toBe('sent');

    // They left the reply box, and the thread shows them behind the staff door, with the name.
    $this->actingAs($agent, 'staff')->getJson('https://localhost/inbox/thread/'.$conversation->identifier().'/files')->assertJsonPath('files', []);
    $thread = $this->actingAs($agent, 'staff')->getJson('https://localhost/inbox/thread/'.$conversation->identifier())->assertOk();
    $shown = collect($thread->json('messages'))->firstWhere('id', $two->identifier());
    expect($shown['media'][0]['url'])->toBe('/inbox/media/'.$two->identifier().'/0')->and($shown['media'][0]['name'])->toBe('receipt.pdf');
});

it('files go without a text; a text that is too long for a caption goes in front of them', function (): void {
    [, $conversation, $agent] = replyFilesScene(maxText: 20);
    $a = addFile($agent, $conversation, pdfFile('a.pdf'))->json('id');
    sendReply($agent, $conversation, ['files' => [$a]])->assertStatus(201);
    $b = addFile($agent, $conversation, pdfFile('b.pdf'))->json('id');
    sendReply($agent, $conversation, ['body' => 'This text is longer than twenty letters', 'files' => [$b], 'idempotency_key' => 'fixture-files-2'])->assertStatus(201);
    sendReply($agent, $conversation, ['body' => 'This text is longer than twenty letters', 'files' => [$b], 'idempotency_key' => 'fixture-files-2'])->assertJsonPath('replayed', true);

    expect(array_map(fn (Message $m): array => [$m->kind, $m->body, $m->media[0]['name'] ?? null], outgoing($conversation)))->toBe([
        ['document', null, 'a.pdf'],
        ['text', 'This text is longer than twenty letters', null],
        ['document', null, 'b.pdf'],
    ]);
    sendReply($agent, $conversation, [])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    sendReply($agent, $conversation, ['body' => 'x', 'files' => []])->assertStatus(422);
});

it('SEC-04, the last gate: a row that does not say "clean" is not sent, whatever wrote it', function (string $status): void {
    [, $conversation, $agent, $adapter] = replyFilesScene();
    $file = addFile($agent, $conversation, pdfFile())->json('id');
    sendReply($agent, $conversation, ['files' => [$file]])->assertStatus(201);
    [$message] = outgoing($conversation);
    DB::table('messages')->where('id', $message->identifier())->update(['media' => json_encode([['scan_status' => $status] + $message->media[0]], JSON_THROW_ON_ERROR)]);

    app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC'));

    expect($adapter->sent)->toBe([])
        ->and($message->refresh()->delivery_state)->toBe('failed_final')
        ->and($message->delivery_error['reason'])->toBe('invalid_content');
})->with(['pending', 'infected', 'failed']);

it('FR-13: a file that failed is tried again as the same message with the same file', function (): void {
    [, $conversation, $agent, $adapter] = replyFilesScene();
    $file = addFile($agent, $conversation, pdfFile())->json('id');
    sendReply($agent, $conversation, ['files' => [$file]])->assertStatus(201);
    $adapter->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::InvalidContent)));
    app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC'));
    [$message] = outgoing($conversation);
    expect($message->delivery_state)->toBe('failed_final');

    $this->actingAs($agent, 'staff')->postJson('https://localhost/inbox/thread/'.$conversation->identifier().'/messages/'.$message->identifier().'/retry')->assertStatus(202);
    bindTenant((string) $conversation->getAttribute('tenant_id'));
    app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC'));

    expect(outgoing($conversation))->toHaveCount(1)
        ->and($message->refresh()->delivery_state)->toBe('sent')
        ->and($adapter->sent[1]->payload->media[0]->storageKey)->toBe($adapter->sent[0]->payload->media[0]->storageKey);
});

it('Doc 07 FR-29: after a lost answer the agent changes the text, and the same file goes with the new message', function (): void {
    [, $conversation, $agent] = replyFilesScene();
    $file = addFile($agent, $conversation, pdfFile())->json('id');
    sendReply($agent, $conversation, ['body' => 'first', 'files' => [$file], 'idempotency_key' => 'fixture-lost'])->assertStatus(201);

    sendReply($agent, $conversation, ['body' => 'second', 'files' => [$file], 'idempotency_key' => 'fixture-new', 'supersedes' => 'fixture-lost'])
        ->assertStatus(201)->assertJsonPath('superseded.waiting', true);

    expect(outgoing($conversation))->toHaveCount(2);
});

it('a reply that names a file that is gone changes nothing: a resolved ticket is not opened again for it', function (): void {
    [, $conversation, $agent] = replyFilesScene();
    DB::table('tickets')->where('conversation_id', $conversation->identifier())->update(['status' => 'resolved']);

    sendReply($agent, $conversation, ['body' => 'Here it is', 'files' => [(string) Str::uuid7()], 'confirm_reopen' => true])
        ->assertStatus(422)->assertJsonPath('code', 'file_gone');

    expect(DB::table('tickets')->where('conversation_id', $conversation->identifier())->value('status'))->toBe('resolved')
        ->and(outgoing($conversation))->toBe([]);
});

it('N-04: the note door takes no file; the file stays with the reply', function (): void {
    [, $conversation, $agent] = replyFilesScene();
    $file = addFile($agent, $conversation, pdfFile())->json('id');

    $note = $this->actingAs($agent, 'staff')->postJson('https://localhost/inbox/thread/'.$conversation->identifier().'/note', ['body' => 'for us', 'files' => [$file]])->assertStatus(201);
    bindTenant((string) $conversation->getAttribute('tenant_id'));

    expect(Message::query()->findOrFail($note->json('message_id'))->media)->toBe([])
        ->and(app(ReplyFiles::class)->waiting($conversation, $agent))->toHaveCount(1);
});

it('a file that is taken away is gone with its object; one that nobody sent goes after seven days; a sent one stays', function (): void {
    [, $conversation, $agent] = replyFilesScene();
    $files = 'https://localhost/inbox/thread/'.$conversation->identifier().'/files/';
    [$away, $sent, $old, $young] = array_map(fn (string $name): string => addFile($agent, $conversation, pdfFile($name.'.pdf'))->json('id'), ['away', 'sent', 'old', 'young']);

    $this->actingAs($agent, 'staff')->get($files.$away)->assertRedirect();
    $this->actingAs($agent, 'staff')->deleteJson($files.$away)->assertNoContent();
    $this->actingAs($agent, 'staff')->deleteJson($files.$away)->assertNotFound();
    sendReply($agent, $conversation, ['files' => [$away]])->assertJsonPath('code', 'file_gone');
    sendReply($agent, $conversation, ['files' => [$sent]])->assertStatus(201);
    $this->actingAs($agent, 'staff')->deleteJson($files.$sent)->assertNoContent();
    bindTenant((string) $conversation->getAttribute('tenant_id'));
    expect(storedUnder($conversation))->toBe(3);

    expect(runScheduledCommand('conversations:reply-files-sweep'))->toBe(0);
    bindTenant((string) $conversation->getAttribute('tenant_id'));
    expect(app(ReplyFiles::class)->find($conversation, $agent, $old))->not->toBeNull();

    // The database gives a row its time (C-11), so the test shortens the wait instead of making a row old.
    expect(runScheduledCommand('conversations:reply-files-sweep', ['--days' => 0]))->toBe(0);
    bindTenant((string) $conversation->getAttribute('tenant_id'));
    expect(app(ReplyFiles::class)->waiting($conversation, $agent))->toBe([])
        ->and(app(ReplyFiles::class)->find($conversation, $agent, $sent))->not->toBeNull()
        ->and(storedUnder($conversation))->toBe(1)
        ->and(MessageUpload::query()->whereKey($young)->value('file_name'))->toBe('');
});

it('the database keeps the promise of the scan: the app cannot point a row at another object, nor delete a row', function (): void {
    [, $conversation, $agent] = replyFilesScene();
    $file = addFile($agent, $conversation, pdfFile())->json('id');

    foreach (["UPDATE message_uploads SET storage_key = 'x' WHERE id = ?", "UPDATE message_uploads SET mime = 'x' WHERE id = ?", 'DELETE FROM message_uploads WHERE id = ?'] as $sql) {
        expect(fn () => DB::transaction(fn () => DB::statement($sql, [$file])))->toThrow(QueryException::class, 'permission denied');
    }
});

it('BR-06: a photo leaves without place, device and time, and still the right way up', function (): void {
    $plain = bareJpeg();
    // An EXIF block with "turned right" (6), a camera name and the marker of a GPS table.
    $tiff = "II\x2A\x00\x08\x00\x00\x00\x02\x00"."\x0F\x01\x02\x00\x04\x00\x00\x00Cam\x00"."\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00"."\x00\x00\x00\x00".'GPS 9.03 38.74';
    $exif = "Exif\0\0".$tiff;
    $photo = substr($plain, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($plain, 2);

    $clean = (string) PhotoDetails::without($photo, 'image/jpeg');

    // … and it is the cleaned photo that the door stores.
    [, $conversation, $agent] = replyFilesScene();
    $id = addFile($agent, $conversation, UploadedFile::fake()->createWithContent('street.jpg', $photo))->assertCreated()->json('id');
    expect(Storage::disk('media')->get((string) MessageUpload::query()->whereKey($id)->value('storage_key')) === $clean)->toBeTrue();

    expect($clean)->not->toContain('GPS')->not->toContain('Cam')
        ->and($clean)->toContain("MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06")
        ->and(getimagesizefromstring($clean)[0] ?? null)->toBe(30)
        ->and(PhotoDetails::without($plain, 'image/jpeg'))->toBe($plain)
        ->and(PhotoDetails::without('not a photo', 'image/jpeg'))->toBeNull();

    ob_start();
    imagewebp(imagecreatetruecolor(8, 8));
    $webp = (string) ob_get_clean();
    ob_start();
    imagepng(imagecreatetruecolor(8, 8));
    $png = (string) ob_get_clean();
    $text = 'Comment'."\0".'secret place';
    $chunk = pack('N', strlen($text)).'tEXt'.$text.pack('N', crc32('tEXt'.$text));
    expect(PhotoDetails::without($webp.'EXIF'.pack('V', 4).'here', 'image/webp'))->toBe($webp)
        ->and(PhotoDetails::without(substr($png, 0, 33).$chunk.substr($png, 33), 'image/png'))->toBe($png);
});

it('BR-06: a comment and a second picture behind the photo go too; a HEIC photo, which this cannot clean, is not taken', function (): void {
    $plain = bareJpeg();
    $segment = static fn (string $marker, string $content): string => "\xFF".$marker.pack('n', strlen($content) + 2).$content;
    // As phones write it: the index of the second picture and a comment in front, the whole second picture behind.
    $second = substr($plain, 0, 2).$segment("\xE1", "Exif\0\0GPS 9.03 38.74").substr($plain, 2);
    $photo = substr($plain, 0, 2).$segment("\xE2", "MPF\0index").$segment("\xFE", 'taken at home').substr($plain, 2).$second;

    expect(PhotoDetails::without($photo, 'image/jpeg'))->toBe($plain)
        ->and(FileTypes::of('image/heic', 'street.heic'))->toBeNull()
        ->and(FileTypes::of('image/heif', 'street.heif'))->toBeNull();
});

it('the name that the customer gets fits the bytes and hides nothing', function (string $given, string $type, string $name): void {
    expect(FileTypes::name($given, $type))->toBe($name);
})->with([
    'a path' => ['C:\\Users\\me\\slip.pdf', 'application/pdf', 'slip.pdf'],
    'a program name on a text' => ['run.bat', 'text/plain', 'run.bat.txt'],
    'turned letters' => ["invoice\u{202E}gpj.pdf", 'application/pdf', 'invoicegpj.pdf'],
    'nothing left' => ['../..', 'image/png', 'file.png'],
    'Amharic' => ['የክፍያ ደረሰኝ.PDF', 'application/pdf', 'የክፍያ ደረሰኝ.pdf'],
]);

it('office files are known by container and ending; a zip that calls itself a photo stays a zip', function (): void {
    expect(FileTypes::of('application/zip', 'list.xlsx'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and(FileTypes::of('application/CDFV2', 'old.doc'))->toBe('application/msword')
        ->and(FileTypes::of('application/CDFV2', 'setup.msi'))->toBeNull()
        ->and(FileTypes::of('application/zip', 'photo.jpg'))->toBe('application/zip')
        ->and(FileTypes::of('image/svg+xml', 'logo.svg'))->toBeNull()
        ->and(FileTypes::of('application/x-dosexec', 'invoice.pdf'))->toBeNull();
});

it('Doc 16 FR-12: with "File Uploads" off nobody adds a file, and one that was added before can be taken out', function (): void {
    [$tenant, $conversation, $agent] = replyFilesScene();
    $pdf = static fn (): UploadedFile => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\nx\n%%EOF");
    $before = addFile($agent, $conversation, $pdf())->assertCreated()->json('id');
    $box = 'https://localhost/inbox/thread/'.$conversation->identifier().'/files';
    $most = static fn (): int => test()->actingAs($agent, 'staff')->getJson($box)->assertOk()->json('max_bytes');
    expect($most())->toBeGreaterThan(0);

    bindTenant($tenant);
    app(App\Domain\Modules\ModuleSwitches::class)->flip('uploads.enabled', false, $agent->identifier(), null, app(App\Domain\Modules\ModuleCatalog::class)->dependents('uploads.enabled'), 'CLOSE ALL');

    addFile($agent, $conversation, $pdf())->assertForbidden()->assertJsonPath('code', 'feature_disabled');
    expect($most())->toBe(0);   // the page takes the paper clip away
    test()->actingAs($agent, 'staff')->deleteJson($box.'/'.$before)->assertNoContent();
    bindTenant($tenant);
    expect(MessageUpload::query()->whereNull('removed_at')->count())->toBe(0);
});
