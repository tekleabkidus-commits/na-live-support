<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Domain\Ai\Orchestrator\AiOrchestrator;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Domain\Conversations\Media\MediaScanner;
use App\Domain\Conversations\Media\ScanVerdict;
use App\Support\Egress\EgressGuard;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Throwable;

/** Can the platform really USE each service it rents? (ADR 0026.) Test data is removed again. */
final class ServiceChecks
{
    public const SCANNER = 'virus scanner';

    public function __construct(private readonly EgressGuard $egress, private readonly ProviderRegistry $providers) {}

    /** @return list<Check> */
    public function all(): array
    {
        return [...$this->caches(), ...$this->outside()];
    }

    /** @return list<Check> */
    public function caches(): array
    {
        return [
            new Check('fast cache', fn (): string => $this->redis('volatile', 'allkeys-lru', false), 'It cannot be reached, or it refused the password. Check the REDIS_VOLATILE_ settings.'),
            new Check('queue cache', fn (): string => $this->redis('durable', 'noeviction', true), 'It cannot be reached, or it refused the password. Check the REDIS_DURABLE_ settings.'),
            new Check('two separate caches', $this->separateCaches(...), 'Could not compare them. Check the two lines above.'),
        ];
    }

    /**
     * On the internet, so each can be slow, or fail for a moment.
     *
     * @return list<Check>
     */
    public function outside(): array
    {
        return [
            new Check('live updates (WebSockets)', $this->live(...), 'The WebSocket service cannot be reached, or it refused the key. Check that it is attached, then deploy again.'),
            new Check('search', $this->search(...), 'The search service cannot be reached. Check MEILISEARCH_HOST.'),
            new Check('file storage', $this->storage(...), 'Files cannot be saved. Check that a private bucket with the disk name "media" is attached, then deploy again.'),
            new Check(self::SCANNER, $this->scanner(...), 'The scanner did not answer. New photos and files stay on hold until it does.'),
            new Check('AI: search by meaning', $this->embeddings(...), 'It could not be checked.'),
            new Check('AI: photos and voice messages', $this->aiMedia(...), 'It could not be checked.'),
            new Check('email', $this->mail(...), 'The mail server refused the login or cannot be reached. Check the MAIL_ settings.'),
        ];
    }

    private function redis(string $name, string $policy, bool $mustKeep): string
    {
        $redis = Redis::connection($name);
        $key = 'platform:doctor:'.Str::random(12);
        $redis->command('setex', [$key, 30, 'x']);
        if ($redis->command('get', [$key]) !== 'x') {
            throw Finding::problem('It answers but does not keep what is written to it.');
        }
        $redis->command('del', [$key]);

        if (laravel_cloud() && config("database.redis.{$name}.scheme") !== 'tls') {
            throw Finding::problem('The connection is not encrypted. Set REDIS_'.strtoupper($name).'_SCHEME to "tls".');
        }

        $actual = $this->info($name, 'memory', 'maxmemory_policy');
        if ($actual !== null && $actual !== $policy) {
            $finding = "When it is full it uses the rule \"{$actual}\". Change the rule to \"{$policy}\".";
            throw $mustKeep ? Finding::problem($finding.' Otherwise work can be thrown away.') : Finding::warning($finding);
        }
        if ($mustKeep && $this->info($name, 'persistence', 'aof_enabled') === '0') {
            throw Finding::warning('It works, but it does not save every change to disk. A crash of this service could lose the work of the last moments.');
        }

        return $actual === null ? 'works (the service does not tell its rule for a full memory; check it on its page: '.$policy.')' : 'works, rule for a full memory: '.$actual;
    }

    private function separateCaches(): string
    {
        $volatile = $this->info('volatile', 'server', 'run_id');
        $durable = $this->info('durable', 'server', 'run_id');
        $same = $volatile !== null && $durable !== null
            ? $volatile === $durable
            : config('database.redis.volatile.host') === config('database.redis.durable.host') && config('database.redis.volatile.port') === config('database.redis.durable.port');

        return $same
            ? throw Finding::problem('Both names point to the same cache. Queues and the fast cache must be two caches, or a full cache destroys work.')
            : 'yes';
    }

    /** One value of INFO; null when the service does not tell. */
    private function info(string $connection, string $section, string $field): ?string
    {
        $info = Redis::connection($connection)->command('info', [$section]);
        $value = is_array($info) ? ($info[$field] ?? null) : null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    private function live(): string
    {
        $broadcaster = config('broadcasting.default') === 'reverb' ? Broadcast::connection('reverb') : null;
        if (! $broadcaster instanceof PusherBroadcaster) {
            throw Finding::problem('Live updates are not switched on. Attach WebSockets, then deploy again.');
        }
        $broadcaster->getPusher()->get('/channels', [], true);

        $browser = config()->array('security.csp.connect_src');
        if ($browser === []) {
            throw Finding::problem('The browser is not allowed to open the live connection. Set SECURITY_CSP_REVERB_ORIGIN to wss:// and the WebSocket host name.');
        }

        return 'accepts our key';
    }

    private function search(): string
    {
        // Not through SearchIndex::client(), which sets no time limit where the Docker proxy checks
        // the addresses. The list of indexes needs the key, unlike /health.
        $status = $this->egress->client(['http_errors' => false] + self::waits(), 'search')->get(
            rtrim(config()->string('services.meilisearch.host'), '/').'/indexes',
            ['headers' => ['Authorization' => 'Bearer '.config()->string('services.meilisearch.key')]],
        )->getStatusCode();
        if ($status !== 200) {
            throw Finding::problem(in_array($status, [401, 403], true)
                ? 'The search service refuses our key. Set MEILISEARCH_KEY to the "Default Admin API Key".'
                : "The search service answered with an error ({$status}).");
        }

        return 'accepts our key';
    }

    /** Never a PROBLEM: without it the AI still finds articles by their words (ADR 0087). */
    private function embeddings(): string
    {
        $address = config('ai.providers.local-embeddings.base_url');
        if (! is_string($address) || $address === '') {
            if ($this->egress->enforced() && in_array('ai', config()->array('egress.off'), true)) {
                return 'not set up, and not needed while AI is off';
            }
            throw Finding::warning('It is off: AI_EMBEDDINGS_BASE_URL is empty. The AI finds an article only when the question has the same words as the article, so it will hand over to a person more often. "Similar tickets" stays empty.');
        }

        try {
            $vectors = $this->providers->driver('local-embeddings', 10)->embeddings([
                'model' => config('ai.default_routing.embeddings.0.model'),
                'input' => ['[FIXTURE] ops:doctor'], // the marker lets it through the guard of a test system
            ])->vectors;
        } catch (Throwable) {
            throw Finding::warning('The embeddings service does not answer, or refuses AI_EMBEDDINGS_KEY. New articles wait until it does; the AI searches by words meanwhile.');
        }
        if (count($vectors[0] ?? []) !== AiOrchestrator::EMBEDDING_DIMENSIONS) {
            throw Finding::warning('The embeddings service runs another model: it must give '.AiOrchestrator::EMBEDDING_DIMENSIONS.' numbers for a text (bge-m3). New articles wait until it does.');
        }

        return 'answers, with the right model size';
    }

    /** Never a PROBLEM, and nobody is asked: a try would cost money (ADR 0088). */
    private function aiMedia(): string
    {
        if ($this->egress->enforced() && in_array('ai', config()->array('egress.off'), true)) {
            return 'not needed while AI is off';
        }
        $missing = array_keys(array_filter(['photos' => 'image', 'voice messages' => 'audio'], static fn (string $tier): bool => config("ai.default_routing.{$tier}") === []));
        if ($missing !== []) {
            throw Finding::warning('The AI cannot read '.implode(' and ', $missing).': no provider is set (AI_MEDIA_BASE_URL, AI_IMAGE_MODEL, AI_AUDIO_MODEL). It says so to the customer or hands over to a person.');
        }
        if ($this->egress->enforced() && $this->egress->refusal(new Uri(config()->string('ai.providers.media.base_url'))) !== null) {
            throw Finding::warning('The address in AI_MEDIA_BASE_URL is not on the list of allowed addresses, so nothing is read. The developer has to add it (config/egress.php).');
        }

        return 'a provider is set for both; it is not tried here, because that costs money';
    }

    private function storage(): string
    {
        $settings = config()->array('filesystems.disks.'.config()->string('media.disk'));
        if (($settings['driver'] ?? null) !== 's3') {
            throw Finding::problem('Files would be saved on the server itself and lost at the next deploy. Attach a private bucket with the disk name "media".');
        }

        // The platform's own bucket and login, only with less patience.
        $disk = Storage::build(['http' => self::waits(), 'retries' => 0] + $settings);
        $path = 'platform-doctor/'.Str::random(20).'.txt';
        $disk->put($path, 'doctor');

        try {
            if ($disk->get($path) !== 'doctor') {
                throw Finding::problem('A test file was saved but could not be read back.');
            }
            if (laravel_cloud() && $disk instanceof FilesystemAdapter) { // Docker's public address is a harness host that only a browser can reach
                $this->links($disk, $path);
            }
        } finally {
            $disk->delete($path);
        }

        return 'saves, reads and deletes; files open only with a signed link';
    }

    private function links(FilesystemAdapter $disk, string $path): void
    {
        $link = $disk->temporaryUrl($path, Carbon::now()->addMinute());
        $client = $this->egress->client(['http_errors' => false] + self::waits(), 'storage');

        try {
            if ($client->get($link)->getStatusCode() !== 200) {
                throw Finding::problem('Signed links do not work, so staff cannot open photos.');
            }
            if ($client->get(strtok($link, '?') ?: $link)->getStatusCode() === 200) {
                throw Finding::problem('STOP — files can be opened by anybody without a signed link. Make the bucket private.');
            }
        } catch (GuzzleException) {
            throw Finding::problem('Signed links do not work, so staff cannot open photos.');
        }
    }

    /** @return array{connect_timeout: int, timeout: int} */
    private static function waits(): array
    {
        return ['connect_timeout' => Limits::seconds('connect'), 'timeout' => Limits::seconds('answer')];
    }

    private function scanner(): string
    {
        $hosted = config('media.scanner') === 'hosted';
        if ($hosted && config('media.hosted_scanner.key') === '') {
            throw Finding::problem('MEDIA_SCANNER_KEY is empty. All photos and files stay on hold until it is set.');
        }

        // The industry's harmless test file, in two parts so this source file is not "infected".
        $virus = 'X5O!P%@AP[4\PZX54(P^)7CC)7}$'.'EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';

        if ($this->scan('Na Live Support test file') !== ScanVerdict::Clean) {
            throw Finding::problem('The scanner did not pass a harmless file, so all photos and files stay on hold.'.($hosted ? ' Usual causes: a wrong MEDIA_SCANNER_KEY, a key for another region (it must be EU), or the monthly number of scans is used up.' : ''));
        }
        if ($this->scan($virus) !== ScanVerdict::Infected) {
            throw Finding::problem('STOP — the scanner did not find the test virus.');
        }

        return 'passes a harmless file and finds the test virus';
    }

    private function scan(string $bytes): ScanVerdict
    {
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            return ScanVerdict::Unavailable;
        }
        fwrite($stream, $bytes);
        rewind($stream);

        try {
            return app(MediaScanner::class)->scan($stream)['verdict'];
        } finally {
            fclose($stream);
        }
    }

    private function mail(): string
    {
        $mailer = config()->string('mail.default');
        $host = config('mail.mailers.smtp.host');
        if ($mailer !== 'smtp' || ! is_string($host)) {
            throw Finding::problem("Email is not sent: MAIL_MAILER is \"{$mailer}\". Set it to \"smtp\".");
        }
        if (! $this->egress->allowsSmtp($host)) {
            throw Finding::problem('The mail server in MAIL_HOST is not on our list of allowed addresses.');
        }

        $transport = Mail::mailer()->getSymfonyTransport();
        if ($transport instanceof SmtpTransport) {
            $stream = $transport->getStream();
            if ($stream instanceof SocketStream) {
                $stream->setTimeout(Limits::seconds('answer')); // sending an email may take longer
            }
            try {
                $transport->start();
                $transport->stop();
            } finally {
                Mail::purge(); // the next email gets its own waiting time again
            }
        }

        return 'the mail server accepts our login (to send a real test: php artisan ops:doctor --mail-to=you@example.com)';
    }
}
