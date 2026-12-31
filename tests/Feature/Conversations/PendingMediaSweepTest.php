<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\InboundMedia;
use App\Domain\Conversations\Adapters\InboundSender;
use App\Domain\Conversations\Adapters\NormalizedInbound;
use App\Domain\Conversations\Media\MediaScanner;
use App\Domain\Conversations\Media\PendingMediaSweep;
use App\Domain\Conversations\Media\ScanVerdict;
use App\Domain\Conversations\Messages\MessageKind;
use App\Domain\Conversations\Storage\ConversationRepository;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramApiError;
use App\Jobs\Conversations\FetchInboundMedia;
use App\Jobs\Conversations\GenerateThumbnails;
use App\Models\Customer;
use App\Models\Message;
use App\Models\TelegramBot;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| A customer's file whose job was lost is found and brought in (Doc 04 FR-10
| step 5, FS-02, NFR-05, EC-11): conversations:media-sweep
|--------------------------------------------------------------------------
|
| Real bytes in the object store, fetched through the egress proxy, scanned by clamd. The queue is
| a list: `mediaWorker()` is the worker that takes one job from it.
*/

beforeEach(function (): void {
    $this->mediaTenants = [];
});

afterEach(function (): void {
    if (DB::connection('pgsql')->transactionLevel() > 0) {
        DB::connection('pgsql')->rollBack();
    }
    cleanupTenants($this->mediaTenants);
});

/** A company whose tenant is bound; the test cleans it up. */
function mediaCompany(): string
{
    $tenant = activateTenant(createTenant());
    test()->mediaTenants = [...test()->mediaTenants, $tenant->identifier()];
    bindTenant($tenant);
    Queue::fake([FetchInboundMedia::class, GenerateThumbnails::class]);

    return $tenant->identifier();
}

/** @param  list<string>  $sources  one item each */
function waitingFile(array $sources, bool $quarantined = false): Message
{
    $customer = Customer::query()->create(['display_name' => 'Fixture', 'is_shell' => true, 'created_source' => 'staff']);
    $conversation = app(ConversationRepository::class)->findOrCreateForInbound('telegram', 'bot-1', 'chat-media-'.uniqid(), $customer->identifier());

    return app(MessageRepository::class)->persistInbound($conversation, new NormalizedInbound(
        externalChatId: $conversation->external_chat_id,
        externalMessageId: 'ext-media-'.uniqid(),
        sender: new InboundSender('user-1', 'Fixture Customer', null),
        kind: MessageKind::Document,
        body: null,
        media: array_map(static fn (string $source): InboundMedia => new InboundMedia(kind: MessageKind::Document, sourceUrl: $source, mime: 'application/pdf', bytes: null), $sources),
        replyToExternalMessageId: null,
        channelMeta: [],
        occurredAt: CarbonImmutable::parse('2026-08-01T10:00:00+00:00'),
        dedupeKey: 'fake:media:'.uniqid(),
    ), $customer->identifier(), $quarantined);
}

function storedFixture(string $bytes = '%PDF-1.4 fixture'): string
{
    $key = 'fixtures/'.uniqid().'/file.pdf';
    Storage::disk('media')->put($key, $bytes);

    return Storage::disk('media')->temporaryUrl($key, CarbonImmutable::now('UTC')->addMinutes(30));
}

/** Time goes by for this message: everything the database wrote down about it is older now (C-11). */
function minutesPass(Message $message, int $minutes): void
{
    commitFixtures();
    DB::connection('pgsql_platform')->update(<<<'SQL'
        UPDATE messages SET created_at = created_at - make_interval(mins => :m), media = (
            SELECT jsonb_agg(item || jsonb_strip_nulls(jsonb_build_object(
                       'attempt_at', (item->>'attempt_at')::timestamptz - make_interval(mins => :m),
                       'asked_at', (item->>'asked_at')::timestamptz - make_interval(mins => :m))) ORDER BY position)
              FROM jsonb_array_elements(media) WITH ORDINALITY AS i (item, position))
         WHERE id = :id
        SQL, ['m' => $minutes, 'id' => $message->identifier()]);
}

/** The scheduler's run. @return int how many jobs it sent */
function mediaSweep(string $tenantId, array $options = []): int
{
    $before = Queue::pushed(FetchInboundMedia::class)->count();
    expect(runScheduledCommand('conversations:media-sweep', $options))->toBe(0);
    bindTenant($tenantId);

    return Queue::pushed(FetchInboundMedia::class)->count() - $before;
}

/** The worker takes the newest job of the list. */
function mediaWorker(): void
{
    app()->call([Queue::pushed(FetchInboundMedia::class)->last(), 'handle']);
}

/** A scanner that does what the test says instead of answering. */
function scannerThat(Closure $does): void
{
    app()->instance(MediaScanner::class, new class($does) implements MediaScanner
    {
        public function __construct(private readonly Closure $does) {}

        public function scan($stream): array
        {
            return ($this->does)() ?? ['verdict' => ScanVerdict::Clean, 'signature' => null];
        }

        public function maxBytes(): ?int
        {
            return null;
        }
    });
}

function databaseGoesAway(): Closure
{
    return static fn () => throw new PDOException('fixture: the database is away');
}

/** @return list<string> the staff's markers in this chat */
function staffMarkers(Message $message): array
{
    return DB::table('messages')->where('conversation_id', $message->conversation_id)->where('kind', 'system')
        ->selectRaw("channel_meta->>'system_code' AS code")->pluck('code')->all();
}

function filesReported(string $tenantId, string $event): int
{
    return DB::table('outbox')->where('tenant_id', $tenantId)->where('name', $event)->count();
}

/** @return array<string, mixed> */
function fileItem(Message $message, int $index = 0): array
{
    return $message->refresh()->media[$index];
}

it('a worker that is killed in the middle leaves the file waiting; the sweep brings it in, once', function (): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture()]);
    minutesPass($message, 60);   // it waited long before its first attempt
    $readBefore = Message::query()->whereKey($message->identifier())->sole();

    $worker = new Process([PHP_BINARY, 'tests/Support/fetch-media-now.php', $tenant, $message->identifier()], base_path(), timeout: 60);
    $worker->start();
    $worker->waitUntil(static fn (string $type, string $said): bool => str_contains($said, 'scanning'));
    expect($worker->isRunning())->toBeTrue($worker->getErrorOutput());

    // While it works: a second job, whoever sent it, does not start.
    (new FetchInboundMedia($message->identifier(), 0))->handle(app(App\Domain\Conversations\Media\MediaPipeline::class), app(MessageRepository::class));
    expect(fileItem($message)['scan_status'])->toBe('pending')
        ->and(fileItem($message)['scan_attempts'])->toBe(1);

    $worker->signal(SIGKILL);
    $worker->wait();
    minutesPass($message, 4);
    expect(mediaSweep($tenant))->toBe(0, 'an attempt can still be running');
    minutesPass($message, 2);
    expect(mediaSweep($tenant))->toBe(1);
    mediaWorker();

    expect(fileItem($message)['scan_status'])->toBe('clean')
        ->and(Storage::disk('media')->get(fileItem($message)['storage_key']))->toBe('%PDF-1.4 fixture')
        ->and(Storage::disk('media')->files(dirname(fileItem($message)['storage_key'])))->toHaveCount(1)
        ->and(filesReported($tenant, 'media.stored'))->toBe(1)
        ->and(Message::query()->where('conversation_id', $message->conversation_id)->count())->toBe(1);

    // The job comes twice, another worker read the message before, and later the sweep looks again: nothing more happens.
    mediaWorker();
    app(App\Domain\Conversations\Media\MediaPipeline::class)->process($readBefore, 0, CarbonImmutable::now('UTC'));
    minutesPass($message, 500);
    expect(mediaSweep($tenant))->toBe(0)
        ->and(filesReported($tenant, 'media.stored'))->toBe(1);
});

it('a job that the queue lost is sent again after five minutes, not before', function (): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture()]);

    minutesPass($message, 4);
    expect(mediaSweep($tenant))->toBe(0);
    minutesPass($message, 2);
    expect(mediaSweep($tenant))->toBe(1);
    mediaWorker();

    expect(fileItem($message)['scan_status'])->toBe('clean');
});

it('a held file whose delayed job was lost is found too', function (): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture()]);
    scannerThat(static fn (): array => ['verdict' => ScanVerdict::Unavailable, 'signature' => null]);
    app()->call([new FetchInboundMedia($message->identifier(), 0), 'handle']);
    expect(fileItem($message)['scan_status'])->toBe('scanning');

    minutesPass($message, 6);
    expect(mediaSweep($tenant))->toBe(1);
    app()->forgetInstance(MediaScanner::class);
    mediaWorker();

    expect(fileItem($message)['scan_status'])->toBe('clean');
});

it('three attempts that never come to an end are the end: failed, with the staff marker, and no fourth fetch', function (): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture()]);
    $scans = 0;
    scannerThat(static function () use (&$scans): never {
        $scans++;
        throw new PDOException('fixture: the database is away');
    });

    expect(fn () => app()->call([new FetchInboundMedia($message->identifier(), 0), 'handle']))->toThrow(PDOException::class);
    foreach ([2, 3] as $attempt) {
        minutesPass($message, 6);
        expect(mediaSweep($tenant))->toBe(1, 'attempt '.$attempt)
            ->and(fn () => mediaWorker())->toThrow(PDOException::class);
    }
    expect(fileItem($message)['scan_status'])->toBe('pending')->and($scans)->toBe(3);

    minutesPass($message, 6);
    expect(mediaSweep($tenant))->toBe(1);
    mediaWorker();
    mediaWorker();

    expect(fileItem($message)['scan_status'])->toBe('failed')
        ->and(fileItem($message)['storage_key'])->toBeNull()
        ->and($scans)->toBe(3)
        ->and(staffMarkers($message))->toBe(['media_failed']);
    minutesPass($message, 500);
    expect(mediaSweep($tenant))->toBe(0);
});

it('a file that the channel does not give any more ends as failed', function (): void {
    $tenant = mediaCompany();
    $bot = TelegramBot::query()->create(['telegram_bot_id' => random_int(1_000_000_000, 9_999_999_999), 'username' => 'fixture_media_bot', 'display_name' => 'Fixture Media Bot', 'mode' => 'direct', 'bot_token' => '900000777:FAKECRED']);
    $message = waitingFile(['telegram-file:'.$bot->id.'/expired-file']);
    app()->instance(TelegramApi::class, $api = new class implements TelegramApi
    {
        public int $asked = 0;

        public function call(string $botToken, string $method, array $params = []): array
        {
            $this->asked++;
            throw TelegramApiError::fromResponse('getFile', 400, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: wrong file_id or the file is temporarily unavailable']);
        }

        public function fileUrl(string $botToken, string $filePath): string
        {
            return '';
        }
    });

    minutesPass($message, 6);
    expect(mediaSweep($tenant))->toBe(1);
    mediaWorker();   // the held file sends its own next jobs from here
    minutesPass($message, 1);
    mediaWorker();
    minutesPass($message, 1);
    mediaWorker();

    expect(fileItem($message)['scan_status'])->toBe('failed')
        ->and($api->asked)->toBe(3)
        ->and(staffMarkers($message))->toBe(['media_failed']);
    minutesPass($message, 500);
    expect(mediaSweep($tenant))->toBe(0);
});

it('a file that is brought in late is scanned like every file: an infected one stays blocked', function (): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture('X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*')]);
    minutesPass($message, 6);
    mediaSweep($tenant);
    mediaWorker();

    expect(fileItem($message)['scan_status'])->toBe('infected')
        ->and(fileItem($message)['storage_key'])->toBeNull();
});

it('a job that only waits in a long queue gets fewer and fewer copies, and does not use up the attempts', function (): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture()]);
    $copies = [];
    for ($minute = 5; $minute <= 180; $minute += 5) {
        minutesPass($message, 5);
        if (mediaSweep($tenant) === 1) {
            $copies[] = $minute;
        }
    }
    expect($copies)->toBe([5, 15, 35, 75, 155]);
    mediaWorker();
    expect(fileItem($message)['scan_status'])->toBe('clean')
        ->and(fileItem($message)['scan_attempts'])->toBe(1);
});

it('after an attempt that died the wait starts from five minutes again', function (): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture()]);
    minutesPass($message, 6);
    mediaSweep($tenant);
    minutesPass($message, 11);
    mediaSweep($tenant);
    scannerThat(databaseGoesAway());
    expect(fn () => mediaWorker())->toThrow(PDOException::class);

    minutesPass($message, 6);
    expect(mediaSweep($tenant))->toBe(1);
});

it('a quarantined message and a company that is not active are left alone', function (): void {
    $tenant = mediaCompany();
    $quarantined = waitingFile([storedFixture()], quarantined: true);
    minutesPass($quarantined, 60);
    expect(mediaSweep($tenant))->toBe(0);

    $message = waitingFile([storedFixture()]);
    minutesPass($message, 60);
    suspendTenant(App\Models\Tenant::query()->findOrFail($tenant));
    expect(mediaSweep($tenant))->toBe(0);
});

it('every company has its own limit, oldest first, and its own files', function (): void {
    $first = mediaCompany();
    $files = [waitingFile([storedFixture()]), waitingFile([storedFixture()]), waitingFile([storedFixture()])];
    foreach ([10, 30, 20] as $i => $minutes) {
        minutesPass($files[$i], $minutes);
    }
    $second = mediaCompany();
    $other = waitingFile([storedFixture()]);
    minutesPass($other, 10);

    expect(mediaSweep($second, ['--limit' => 2]))->toBe(3);
    $sent = Queue::pushed(FetchInboundMedia::class)->groupBy('tenantId')->map(fn ($jobs) => $jobs->pluck('messageId')->all());
    expect($sent[$first])->toBe([$files[1]->identifier(), $files[2]->identifier()])
        ->and($sent[$second])->toBe([$other->identifier()]);
});

it('a queue that is away: nothing is noted, and the next run sends it', function (): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture()]);
    minutesPass($message, 6);
    $queue = Queue::getFacadeRoot();
    Queue::swap(new class(app()) extends Illuminate\Queue\QueueManager
    {
        public function connection($name = null)
        {
            throw new RedisException('fixture: the queue is away');
        }
    });
    expect(app(PendingMediaSweep::class)->sweep(50))->toBe(0)
        ->and(fileItem($message))->not->toHaveKey('asked_at');

    Queue::swap($queue);
    expect(mediaSweep($tenant))->toBe(1);
});

it('two workers with two files of one message do not undo each other', function (): void {
    mediaCompany();
    $message = waitingFile([storedFixture(), storedFixture()]);
    $seenByTheSecond = Message::query()->whereKey($message->identifier())->sole();
    $messages = app(MessageRepository::class);

    $messages->updateMediaItem($message, 0, ['scan_status' => 'clean', 'storage_key' => 'fixture-0', 'thumbs' => ['160' => 'a']]);
    $messages->updateMediaItem($seenByTheSecond, 1, ['scan_status' => 'infected']);

    expect(fileItem($message)['scan_status'])->toBe('clean')
        ->and(fileItem($message)['thumbs'])->toBe(['160' => 'a'])
        ->and(fileItem($message, 1)['scan_status'])->toBe('infected')
        ->and(fn () => $messages->updateMediaItem($message, 2, []))->toThrow(DomainException::class);
});

it('only the file that waits is sent in again, not the finished one beside it', function (): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture(), storedFixture()]);
    app()->call([new FetchInboundMedia($message->identifier(), 0), 'handle']);
    minutesPass($message, 60);

    expect(mediaSweep($tenant))->toBe(1)
        ->and(Queue::pushed(FetchInboundMedia::class)->last()->index)->toBe(1);
});

it('the question goes by the small index, as the app\'s login', function (): void {
    $tenant = mediaCompany();
    DB::statement('SET LOCAL enable_seqscan = off');
    $question = (new ReflectionClassConstant(PendingMediaSweep::class, 'DUE'))->getValue();
    $plan = collect(DB::select('EXPLAIN '.$question, ['wait' => 5, 'limit' => 50]))->pluck('QUERY PLAN')->implode("\n");

    expect($plan)->toContain('media_open_index')->not->toContain('Seq Scan on messages');
});

it('the scheduler runs it every minute, and a killed run does not block it for a day', function (): void {
    $event = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())
        ->first(static fn ($event): bool => str_contains((string) $event->command, 'conversations:media-sweep'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(5);
});

it('copies that waited together do not use up the three tries when the scanner is away for a moment', function (): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture()]);
    foreach ([6, 11] as $minutes) {
        minutesPass($message, $minutes);
        expect(mediaSweep($tenant))->toBe(1);
    }
    scannerThat(static fn (): array => ['verdict' => ScanVerdict::Unavailable, 'signature' => null]);
    foreach (range(1, 3) as $copy) {   // the first job and the two copies, one right after the other
        app()->call([new FetchInboundMedia($message->identifier(), 0), 'handle']);
    }
    expect(fileItem($message)['scan_status'])->toBe('scanning')
        ->and(fileItem($message)['scan_attempts'])->toBe(1);

    app()->forgetInstance(MediaScanner::class);
    minutesPass($message, 1);
    mediaWorker();   // the held file's own next job
    expect(fileItem($message)['scan_status'])->toBe('clean');
});

it('a job of the sweep that runs when the file is on hold again leaves it alone and uses up no try', function (int $minutesLater): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture()]);
    minutesPass($message, 6);
    expect(mediaSweep($tenant))->toBe(1);
    $copy = Queue::pushed(FetchInboundMedia::class)->last();

    // The first job was only late. The scanner is away in that moment: the file is on hold, its next job is on its way.
    scannerThat(static fn (): array => ['verdict' => ScanVerdict::Unavailable, 'signature' => null]);
    app()->call([new FetchInboundMedia($message->identifier(), 0), 'handle']);
    $next = Queue::pushed(FetchInboundMedia::class)->last();
    $jobs = Queue::pushed(FetchInboundMedia::class)->count();
    minutesPass($message, $minutesLater);

    app()->call([unserialize(serialize($copy)), 'handle']);
    expect(fileItem($message)['scan_attempts'])->toBe(1)
        ->and(Queue::pushed(FetchInboundMedia::class))->toHaveCount($jobs);

    app()->forgetInstance(MediaScanner::class);
    app()->call([$next, 'handle']);
    expect(fileItem($message)['scan_status'])->toBe('clean')
        ->and(fileItem($message)['scan_attempts'])->toBe(2);
})->with(['a minute later' => 1, 'four minutes later, in a long queue' => 4]);

it('EC-11: a scanner that refuses at once: the file stays on hold for fifteen minutes, then staff are told; it is stored nowhere', function (): void {
    mediaCompany();
    $message = waitingFile([storedFixture()]);
    $refuses = new App\Domain\Conversations\Media\ClamdClient('clamav', 9999, 1); // a real closed port
    app()->instance(MediaScanner::class, $refuses);
    $start = CarbonImmutable::parse('2026-08-01T10:00:00+00:00');
    $job = new FetchInboundMedia($message->identifier(), 0);

    try {
        foreach (range(0, 14) as $minute) {
            CarbonImmutable::setTestNow($start->addMinutes($minute));
            app()->call([$job, 'handle']);
            expect(fileItem($message)['scan_status'])->toBe('scanning', "minute {$minute}")
                ->and(staffMarkers($message))->toBe([]);
        }
        expect(Queue::pushed(FetchInboundMedia::class))->toHaveCount(15); // each attempt sent the next one

        CarbonImmutable::setTestNow($start->addMinutes(15));
        app()->call([$job, 'handle']);
    } finally {
        CarbonImmutable::setTestNow();
    }

    expect(fileItem($message)['scan_status'])->toBe('quarantined_pending')
        ->and(fileItem($message)['storage_key'])->toBeNull()
        ->and(staffMarkers($message))->toBe(['media_quarantined_pending'])
        ->and(Queue::pushed(FetchInboundMedia::class))->toHaveCount(15);
});

it('EC-11: a scanner that comes back within the fifteen minutes: the file is brought in, and it still has its three tries', function (): void {
    mediaCompany();
    $message = waitingFile([storedFixture()]);
    $source = $message->media[0]['source_url'];
    $start = CarbonImmutable::parse('2026-08-01T10:00:00+00:00');
    $at = static function (int $minute) use ($start, $message): void {
        CarbonImmutable::setTestNow($start->addMinutes($minute));
        app()->call([new FetchInboundMedia($message->identifier(), 0), 'handle']);
    };

    try {
        scannerThat(static fn (): array => ['verdict' => ScanVerdict::Unavailable, 'signature' => null]);
        array_map($at, range(0, 5));
        app()->forgetInstance(MediaScanner::class);

        // It is back, and now the file does not come, twice.
        app(MessageRepository::class)->updateMediaItem($message, 0, ['source_url' => $source.'-gone']);
        array_map($at, [6, 7]);
        expect(fileItem($message)['scan_status'])->toBe('scanning');
        app(MessageRepository::class)->updateMediaItem($message, 0, ['source_url' => $source]);
        $at(8);
    } finally {
        CarbonImmutable::setTestNow();
    }

    expect(fileItem($message)['scan_status'])->toBe('clean')
        ->and(staffMarkers($message))->toBe([]);
});

it('NFR-05: a scanner that is there and cannot scan this file is asked three times, not for fifteen minutes; what it gave no answer to before does not count', function (): void {
    mediaCompany();
    $message = waitingFile([storedFixture()]);
    $start = CarbonImmutable::parse('2026-08-01T10:00:00+00:00');
    $asked = 0;
    $status = [];

    try {
        foreach (range(0, 5) as $minute) {
            CarbonImmutable::setTestNow($start->addMinutes($minute));
            scannerThat(static function () use ($minute, &$asked): array {
                $asked++;

                return ['verdict' => ScanVerdict::Unavailable, 'signature' => null] + ($minute < 2 ? [] : ['of_this_file' => true]);
            });
            app()->call([new FetchInboundMedia($message->identifier(), 0), 'handle']);
            $status[] = fileItem($message)['scan_status'];
        }
    } finally {
        CarbonImmutable::setTestNow();
    }

    expect($status)->toBe(['scanning', 'scanning', 'scanning', 'scanning', 'quarantined_pending', 'quarantined_pending'])
        ->and($asked)->toBe(5)
        ->and(fileItem($message)['storage_key'])->toBeNull()
        ->and(staffMarkers($message))->toBe(['media_quarantined_pending']);
});

it('after a long wait for the scanner a file that does not come once is tried again, three times in all', function (): void {
    mediaCompany();
    $message = waitingFile([storedFixture()]);
    scannerThat(static fn (): array => ['verdict' => ScanVerdict::Unavailable, 'signature' => null]);
    $start = CarbonImmutable::parse('2026-08-01T10:00:00+00:00');
    $status = [];

    try {
        foreach (range(0, 16) as $minute) {
            CarbonImmutable::setTestNow($start->addMinutes($minute));
            if ($minute === 14) {
                app(MessageRepository::class)->updateMediaItem($message, 0, ['source_url' => $message->media[0]['source_url'].'-gone']);
            }
            app()->call([new FetchInboundMedia($message->identifier(), 0), 'handle']);
            $status[$minute] = fileItem($message)['scan_status'];
        }
    } finally {
        CarbonImmutable::setTestNow();
    }

    expect([$status[14], $status[15], $status[16]])->toBe(['scanning', 'scanning', 'failed'])
        ->and(staffMarkers($message))->toBe(['media_failed']);
});

it('EC-11: the fifteen minutes begin when the scanner first gives no answer, not when the file first did not come', function (): void {
    mediaCompany();
    $message = waitingFile([storedFixture()]);
    $source = $message->media[0]['source_url'];
    scannerThat(static fn (): array => ['verdict' => ScanVerdict::Unavailable, 'signature' => null]);
    $start = CarbonImmutable::parse('2026-08-01T10:00:00+00:00');
    $status = [];

    try {
        foreach ([0 => '-gone', 16 => '', 30 => '', 31 => ''] as $minute => $ending) {
            CarbonImmutable::setTestNow($start->addMinutes($minute));
            app(MessageRepository::class)->updateMediaItem($message, 0, ['source_url' => $source.$ending]);
            app()->call([new FetchInboundMedia($message->identifier(), 0), 'handle']);
            $status[$minute] = fileItem($message)['scan_status'];
        }
    } finally {
        CarbonImmutable::setTestNow();
    }

    expect($status)->toBe([0 => 'scanning', 16 => 'scanning', 30 => 'scanning', 31 => 'quarantined_pending']);
});

it('clamd: an error about the file is told from a trouble of its own', function (string $reply, bool $ofThisFile): void {
    $server = new Process([PHP_BINARY, '-r', <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($s, false), "\n";
        $c = stream_socket_accept($s, 20);
        stream_get_contents($c, 10 + 4 + 7 + 4);  // the command, one piece of seven bytes, the end piece
        fwrite($c, $argv[1]."\0");
        PHP, $reply], timeout: 30);
    $server->start();
    $server->waitUntil(static fn (string $type, string $out): bool => str_contains($out, "\n"));
    $file = fopen('php://temp', 'r+');
    fwrite($file, 'fixture');
    rewind($file);

    try {
        $port = (int) substr((string) strrchr(trim($server->getOutput()), ':'), 1);
        $answer = (new App\Domain\Conversations\Media\ClamdClient('127.0.0.1', $port, 10))->scan($file);
    } finally {
        $server->stop(1);
    }

    expect($answer['verdict'])->toBe(ScanVerdict::Unavailable)->and($answer['of_this_file'] ?? null)->toBe($ofThisFile);
})->with([
    'a file it cannot read' => ["stream: Can't read file ERROR", true],
    'a file above its own limit' => ['INSTREAM size limit exceeded. ERROR', true],
    'its disk is full' => ['Error writing to temporary file ERROR', false],
    'no memory for the scan' => ["stream: Can't allocate memory ERROR", false],
    'no room for the scan' => ["stream: Can't create temporary file ERROR", false],
    'it could not begin' => ['Error processing command. ERROR', false],
]);

it('a scanner that hangs holds a large file up for its waiting time, not for the time of every piece', function (int $bytes): void {
    $silent = stream_socket_server('tcp://127.0.0.1:0'); // takes the line and never reads or answers
    expect($silent)->not->toBeFalse();
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($silent, false), ':'), 1);
    $file = fopen('php://temp', 'r+');
    fwrite($file, str_repeat('x', $bytes));
    rewind($file);

    $began = hrtime(true);
    $answer = (new App\Domain\Conversations\Media\ClamdClient('127.0.0.1', $port, 1))->scan($file);
    $seconds = (hrtime(true) - $began) / 1e9;
    fclose($silent);

    expect($answer['verdict'])->toBe(ScanVerdict::Unavailable)
        ->and($seconds)->toBeLessThan(5.0);
})->with(['a small file' => 1000, 'a file of 25 MB' => 25 * 1024 * 1024]);

it('a job that was in the queue before this version still runs', function (): void {
    mediaCompany();
    $message = waitingFile([storedFixture()]);
    // Written out by hand, as the version before `sentAgain` put it in the queue: these fields and no other.
    $field = static fn (string $name, string|int|null $value): string => serialize($name).serialize($value);
    $fields = $field('messageId', $message->identifier()).$field('index', 0).$field('tenantId', app(TenantContext::class)->tenantId()).$field('queue', 'media');
    $job = unserialize(sprintf('O:%d:"%s":4:{%s}', strlen(FetchInboundMedia::class), FetchInboundMedia::class, $fields));

    expect($job)->toBeInstanceOf(FetchInboundMedia::class);
    app()->call([$job, 'handle']);
    expect(fileItem($message)['scan_status'])->toBe('clean');
});

it('an attempt that died does not start the fifteen minutes of a file on hold', function (): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture()]);
    scannerThat(databaseGoesAway());
    expect(fn () => app()->call([new FetchInboundMedia($message->identifier(), 0), 'handle']))->toThrow(PDOException::class);

    CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addMinutes(20));
    minutesPass($message, 20);
    mediaSweep($tenant);
    scannerThat(static fn (): array => ['verdict' => ScanVerdict::Unavailable, 'signature' => null]);
    mediaWorker();
    CarbonImmutable::setTestNow();

    expect(fileItem($message)['scan_status'])->toBe('scanning')
        ->and(staffMarkers($message))->toBe([]);
});

it('a worker whose attempt was taken over by a newer one changes nothing any more', function (Closure $answer): void {
    $tenant = mediaCompany();
    $message = waitingFile([storedFixture()]);
    // In the middle of the scan its database session is replaced, the lock is gone, and another worker brings the file in.
    scannerThat(static function () use ($message, $answer): array {
        app(MessageRepository::class)->updateMediaItem($message, 0, ['scan_status' => 'clean', 'scan_attempts' => 2, 'storage_key' => 'fixture-of-the-other']);

        return $answer();
    });
    app()->call([new FetchInboundMedia($message->identifier(), 0), 'handle']);

    expect(fileItem($message)['scan_status'])->toBe('clean')
        ->and(fileItem($message)['storage_key'])->toBe('fixture-of-the-other')
        ->and(filesReported($tenant, 'media.stored') + filesReported($tenant, 'media.infected'))->toBe(0)
        ->and(staffMarkers($message))->toBe([])
        ->and(Queue::pushed(FetchInboundMedia::class))->toHaveCount(0);
})->with([
    'clean' => [static fn (): array => ['verdict' => ScanVerdict::Clean, 'signature' => null]],
    'infected' => [static fn (): array => ['verdict' => ScanVerdict::Infected, 'signature' => 'fixture']],
    'no answer' => [static fn (): array => ['verdict' => ScanVerdict::Unavailable, 'signature' => null]],
]);

it('a file that is too large and comes late: staff see it; the customer is told only while the message is of today and still there', function (int $minutes, bool $deleted, int $notices): void {
    $tenant = mediaCompany();
    app(App\Support\Settings\SettingsRepository::class)->set('media.max_mb', 1, tenantSurface: false);
    $message = waitingFile([storedFixture(random_bytes(1_572_864))]);
    if ($deleted) {
        DB::table('messages')->where('id', $message->identifier())->update(['deleted_at' => DB::raw('clock_timestamp()')]);
    }
    minutesPass($message, $minutes);
    mediaSweep($tenant);
    mediaWorker();
    bindTenant($tenant);

    expect(fileItem($message)['scan_status'])->toBe('rejected')
        ->and(staffMarkers($message))->toBe(['media_rejected'])
        ->and(DB::table('messages')->where('conversation_id', $message->conversation_id)->where('direction', 'out')->count())->toBe($notices);
})->with(['an hour ago' => [60, false, 1], 'two days ago' => [2880, false, 0], 'an hour ago, removed by the customer' => [60, true, 0]]);

it('the index can be built again after a run that was cut, also when a new month came between', function (): void {
    $migrator = DB::connection('pgsql_migrator');
    $migration = require database_path('migrations/2026_12_31_000100_messages_media_open_index.php');
    $onMigrator = static function (string $way) use ($migration): void {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_migrator');
        try {
            $migration->{$way}();
        } finally {
            DB::setDefaultConnection($default);
        }
    };
    $broken = static fn (): array => $migrator->select("SELECT c.relname FROM pg_index x JOIN pg_class c ON c.oid = x.indexrelid WHERE c.relname LIKE '%media\\_open%' AND NOT x.indisvalid");
    DB::connection('pgsql')->rollBack();

    try {
        $onMigrator('down');
        // Cut after the parent, one month attached, one half built under its name; then partitions:maintain made a month.
        $on = '(tenant_id, created_at) WHERE NOT quarantined AND (media @> \'[{"scan_status": "pending"}]\'::jsonb OR media @> \'[{"scan_status": "scanning"}]\'::jsonb)';
        $migrator->statement("CREATE INDEX messages_media_open_index ON ONLY messages {$on}");
        $migrator->statement('CREATE INDEX messages_default_media_open_index ON messages_default (tenant_id)');
        $migrator->statement("CREATE TABLE messages_2099_01 PARTITION OF messages FOR VALUES FROM ('2099-01-01') TO ('2099-02-01')");
        expect($broken())->toHaveCount(1);

        $onMigrator('up');
        $onMigrator('up');

        expect($broken())->toBe([])
            ->and($migrator->scalar("SELECT count(*) FROM pg_inherits WHERE inhparent = 'messages_media_open_index'::regclass"))
            ->toBe($migrator->scalar("SELECT count(*) FROM pg_inherits WHERE inhparent = 'messages'::regclass"));
    } finally {
        $migrator->select("SELECT set_config('app.tenant_id', '00000000-0000-0000-0000-000000000000', false)");
        $migrator->statement('ALTER TABLE messages DETACH PARTITION messages_2099_01');
        $migrator->statement('DROP TABLE messages_2099_01');
        $onMigrator('up');
        DB::purge('pgsql_migrator');
    }
});
