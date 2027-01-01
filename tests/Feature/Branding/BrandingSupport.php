<?php

declare(strict_types=1);

use App\Domain\Branding\Senders\DnsRecords;
use App\Domain\Conversations\Media\MediaScanner;
use App\Domain\Conversations\Media\ScanVerdict;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../Settings/SettingsSupport.php';

/**
 * A company with one person who may change its look, a disk of its own and a scanner that finds nothing.
 *
 * @return array{0: Tenant, 1: User}
 */
function brandScene(): array
{
    // Its own folder: test runs beside each other would empty one another's.
    $disk = brandDisk();
    Storage::fake($disk);
    config(['media.disk' => $disk, 'media.sse' => false]);
    brandScanner(ScanVerdict::Clean);

    return settingsScene(['settings.view', 'settings.edit', 'branding.edit']);
}

function brandDisk(): string
{
    return 'brand-test-'.config()->string('database.connections.pgsql.database');
}

function brandScanner(ScanVerdict $verdict): void
{
    app()->instance(MediaScanner::class, new class($verdict) implements MediaScanner
    {
        public function __construct(private readonly ScanVerdict $verdict) {}

        public function scan($stream): array
        {
            return ['verdict' => $this->verdict, 'signature' => null];
        }

        public function maxBytes(): ?int
        {
            return null;
        }
    });
}

/** The mail service of this installation is set up. */
function brandMailService(): void
{
    config(['branding.spf_include' => 'mail.platform.example', 'branding.dkim_selector' => 'na1']);
}

/** @param array<string, list<string>|null> $records a name that is not in here has no records; null: nobody answers */
function brandDns(array $records): void
{
    brandMailService();
    app()->instance(DnsRecords::class, new class($records) implements DnsRecords
    {
        /** @param array<string, list<string>|null> $records */
        public function __construct(private readonly array $records) {}

        public function texts(string $name): ?array
        {
            return array_key_exists($name, $this->records) ? $this->records[$name] : [];
        }
    });
}

/** The records of a domain that is set up as the page asks for. @return array<string, list<string>> */
function brandRecords(string $domain, ?string $proof = null): array
{
    // What this company was told to add, as its page shows it: the proof is made once for each company.
    brandMailService();
    $proof ??= app(App\Domain\Branding\Senders\SenderDomains::class)->wanted($domain)[0]['value'] ?? '';

    return [
        "_support-verify.{$domain}" => [$proof],
        $domain => ['v=spf1 include:mail.platform.example ~all'],
        "na1._domainkey.{$domain}" => ['v=DKIM1; k=rsa; p=MIIB'],
        "_dmarc.{$domain}" => ['v=DMARC1; p=quarantine'],
    ];
}

/** @param array<string, mixed> $changes */
function brandSave(User $user, array $changes): TestResponse
{
    return settingsApi($user, 'PUT', '/branding/draft', ['changes' => $changes]);
}

/** Publishes the draft as it stands. */
function brandPublish(User $user, ?string $typed = null): TestResponse
{
    $draft = settingsApi($user, 'POST', '/branding/draft/here')->json('desk');

    return settingsApi($user, 'POST', '/branding/publish', [
        'draft' => $draft['id'] ?: (string) Illuminate\Support\Str::uuid7(), 'revision' => $draft['revision'], 'typed' => $typed ?? app(App\Domain\Branding\ThemeStore::class)->draft()['product_name'] ?? '',
    ]);
}

function brandPng(int $width, int $height, ?array $rgb = null): string
{
    $image = imagecreatetruecolor($width, $height);
    [$r, $g, $b] = $rgb ?? [10, 122, 90];
    imagefill($image, 0, 0, (int) imagecolorallocate($image, $r, $g, $b));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function brandUpload(User $user, string $kind, string $name, string $bytes): TestResponse
{
    $response = test()->actingAs($user, 'staff')->post("https://localhost/admin/settings/branding/pictures/{$kind}", ['file' => UploadedFile::fake()->createWithContent($name, $bytes)], ['Accept' => 'application/json']);
    bindTenant($GLOBALS['__settings_tenant']);

    return $response;
}
