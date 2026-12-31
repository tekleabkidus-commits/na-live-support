<?php

declare(strict_types=1);

namespace App\Domain\Audit\Anchors;

use App\Support\Egress\EgressGuard;
use Aws\Handler\Guzzle\GuzzleHandler;
use Aws\S3\S3Client;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client;
use RuntimeException;

/**
 * Writes the seal as an object that nobody can change or delete until its lock ends (S3 Object
 * Lock, compliance mode). The key needs s3:PutObject and s3:PutObjectRetention and nothing else:
 * whoever holds it can add seals, not remove one (SEC-05).
 */
final class S3ObjectLockAnchor implements AnchorDriver
{
    /** @param (callable(\Psr\Http\Message\RequestInterface): \GuzzleHttp\Promise\PromiseInterface)|null $wire in place of the network, for a test */
    public function __construct(private readonly EgressGuard $egress, private readonly mixed $wire = null) {}

    public function write(array $seal): string
    {
        $bucket = config('audit.anchor.s3.bucket');
        if (! is_string($bucket) || $bucket === '') {
            throw new RuntimeException('AUDIT_ANCHOR_BUCKET is not set.');
        }
        $key = sprintf('audit-seals/%s/%s.json', $seal['tenant'], $seal['day']);
        $this->client()->putObject([
            'Bucket' => $bucket, 'Key' => $key, 'Body' => json_encode($seal, JSON_THROW_ON_ERROR), 'ContentType' => 'application/json',
            'ObjectLockMode' => 'COMPLIANCE',
            'ObjectLockRetainUntilDate' => CarbonImmutable::parse($seal['day'], 'UTC')->addYears(config()->integer('audit.anchor.s3.lock_years'))->toIso8601String(),
            'ChecksumAlgorithm' => 'SHA256',
        ]);

        return $bucket.'/'.$key;
    }

    private function client(): S3Client
    {
        /** @var array{region: string, endpoint: string|null, key: string|null, secret: string|null} $config */
        $config = config()->array('audit.anchor.s3');

        return new S3Client(array_filter([
            'version' => 'latest', 'region' => $config['region'], 'endpoint' => $config['endpoint'], 'use_path_style_endpoint' => $config['endpoint'] !== null,
            'credentials' => ['key' => (string) $config['key'], 'secret' => (string) $config['secret']],
            'http_handler' => $this->wire !== null ? new GuzzleHandler(new Client(['handler' => $this->wire])) : ($this->egress->enforced() ? new GuzzleHandler($this->egress->client([], 'anchor')) : null),
        ], static fn (mixed $v): bool => $v !== null));
    }
}
