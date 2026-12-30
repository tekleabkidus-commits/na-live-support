<?php

declare(strict_types=1);

use App\Domain\Auth\Webhooks\ReplayGuard;
use App\Domain\Sms\Gateways\FixtureGatewaySeeder;
use App\Domain\Sms\Gateways\GatewayCredentials;
use App\Domain\Sms\Gateways\GatewayWriter;
use App\Http\Middleware\VerifyWebhookSecret;
use App\Jobs\Sms\ProcessDlrJob;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/PipelineSupport.php';

/*
| Doc 02 FR-24, Doc 14 FR-13/FR-15: a gateway's message counts as taken when it IS taken. Until then the
| gateway hears no "accepted", and its next try is taken like a first one.
*/

/** @return array{tenant: string, dlr: string, mo: string} the two doors of a gateway that signs nothing */
function unsignedDoors(): array
{
    $scene = smsPipeScene();
    $gateway = app(GatewayWriter::class)->create(
        'Unsigned (FIXTURE profile)', 'http_generic', FixtureGatewaySeeder::referenceMapping('http://mock-sms:8082/reference'),
        'fixture-reference-token', '00000000-0000-7000-8000-0000000000aa', signingDlr: false, isFixture: true,
    );
    $dlr = str_replace((string) config('sms.dlr_callback_base'), 'https://localhost', (string) app(GatewayCredentials::class)->callbackUrl($gateway, false));

    return ['tenant' => $scene['tenant']->identifier(), 'dlr' => $dlr, 'mo' => str_replace('/sms/dlr/', '/sms/mo/', $dlr)];
}

/** @param  array<string, string>  $body */
function gatewaySays(string $path, array $body): TestResponse
{
    return test()->postJson($path, $body);
}

/**
 * While $work runs, the queue is one that $connect answers for.
 *
 * @param  Closure(): Illuminate\Contracts\Queue\Queue  $connect
 */
function withQueue(Closure $connect, Closure $work): void
{
    $name = 'fixture-'.bin2hex(random_bytes(4));
    Queue::extend($name, static fn (): ConnectorInterface => new class($connect) implements ConnectorInterface
    {
        public function __construct(private Closure $connect) {}

        public function connect(array $config): Illuminate\Contracts\Queue\Queue
        {
            return ($this->connect)();
        }
    });
    $before = config('queue.default');
    config(['queue.connections.'.$name => ['driver' => $name], 'queue.default' => $name]);
    try {
        $work();
    } finally {
        config(['queue.default' => $before]);
    }
}

function withoutTheQueue(Closure $work): void
{
    withQueue(static fn (): never => throw new RedisException('fixture: the queue does not answer'), $work);
}

/** @return list<string> the marks of this company */
function webhookMarks(string $tenantId): array
{
    return array_values(array_filter(
        array_map(static fn (string $key): string => (string) strstr($key, 't:'.$tenantId), Redis::connection('volatile')->keys('*'.$tenantId.':webhook-nonce:*')),
    ));
}

const DELIVERY_REPORT = ['message_id' => 'fixture-dlr-77', 'status' => 'delivered'];

it('a delivery report that could not be queued is taken when the gateway sends it again', function (): void {
    $doors = unsignedDoors();
    withoutTheQueue(fn () => expect(gatewaySays($doors['dlr'], DELIVERY_REPORT)->getStatusCode())->toBeGreaterThanOrEqual(500));

    Queue::fake();
    gatewaySays($doors['dlr'], DELIVERY_REPORT)->assertStatus(202)->assertJsonPath('accepted', true);
    Queue::assertPushed(ProcessDlrJob::class, 1);

    // Now it is taken: once more is a replay, and nothing is processed.
    gatewaySays($doors['dlr'], DELIVERY_REPORT)->assertStatus(202)->assertExactJson(['replay' => 'ignored']);
    Queue::assertPushed(ProcessDlrJob::class, 1);
});

it('the same on the door of a gateway that signs', function (): void {
    [$tenant, $key] = webhookFixture('sms_gateway', ['hmac_secret' => 'fixture-dlr-hmac-secret']);
    bindTenant($tenant);
    $credential = DB::table('webhook_credentials')->value('id');
    $gateway = app(GatewayWriter::class)->create('Signing (FIXTURE profile)', 'http_generic', FixtureGatewaySeeder::referenceMapping('http://mock-sms:8082/reference'),
        'fixture-reference-token', '00000000-0000-7000-8000-0000000000aa', signingDlr: true, isFixture: true);
    DB::table('sms_gateways')->where('id', $gateway->identifier())->update(['webhook_credential_id' => $credential]);

    $body = json_encode(DELIVERY_REPORT, JSON_THROW_ON_ERROR);
    $time = (string) CarbonImmutable::now()->getTimestamp();
    $says = static fn (): TestResponse => test()->call('POST', 'https://localhost/api/webhooks/sms/dlr', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.$key, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        'HTTP_'.str_replace('-', '_', strtoupper(VerifyWebhookSecret::TIMESTAMP_HEADER)) => $time,
        'HTTP_'.str_replace('-', '_', strtoupper(VerifyWebhookSecret::NONCE_HEADER)) => 'fixture-nonce-once',
        'HTTP_'.str_replace('-', '_', strtoupper(VerifyWebhookSecret::SIGNATURE_HEADER)) => hash_hmac('sha256', $time.'.fixture-nonce-once.'.$body, 'fixture-dlr-hmac-secret'),
    ], $body);

    withoutTheQueue(fn () => expect($says()->getStatusCode())->toBeGreaterThanOrEqual(500));
    Queue::fake();
    $says()->assertStatus(202)->assertJsonPath('accepted', true);
    Queue::assertPushed(ProcessDlrJob::class, 1);
    $says()->assertForbidden();
});

it('a STOP that could not be written is taken when the gateway sends it again (N-16)', function (): void {
    $doors = unsignedDoors();
    $stop = ['from' => '251900005577', 'text' => 'STOP'];
    $broken = true;
    DB::listen(static function ($query) use (&$broken): void {
        if ($broken && str_contains($query->sql, 'sms_optouts')) {
            throw new RuntimeException('fixture: the database does not answer');
        }
    });
    expect(gatewaySays($doors['mo'], $stop)->getStatusCode())->toBe(500);
    $broken = false;

    gatewaySays($doors['mo'], $stop)->assertStatus(202)->assertJsonPath('opted_out', true);

    bindTenant($doors['tenant']);
    expect(DB::table('sms_optouts')->where('phone', '+251900005577')->count())->toBe(1);
});

it('a STOP that is taken a second time, because its mark was lost, writes nothing more', function (): void {
    $doors = unsignedDoors();
    $stop = ['from' => '251900005588', 'text' => 'STOP'];
    gatewaySays($doors['mo'], $stop)->assertStatus(202)->assertJsonPath('opted_out', true);
    Redis::connection('volatile')->del(webhookMarks($doors['tenant'])[0]);

    gatewaySays($doors['mo'], $stop)->assertStatus(202)->assertJsonPath('opted_out', true);

    bindTenant($doors['tenant']);
    expect(DB::table('sms_optouts')->where('phone', '+251900005588')->count())->toBe(1)
        ->and(DB::table('outbox')->where('name', 'sms.optout.added')->count())->toBe(1)
        ->and(DB::table('audit_log')->where('action_key', 'sms.optout.added')->count())->toBe(1);
});

it('while the first try still runs, or died, a repeat is not told "accepted"; soon after it is taken', function (): void {
    $doors = unsignedDoors();
    $redis = Redis::connection('volatile');
    $left = null;
    $dies = static function () use ($doors, $redis, &$left): never {
        [$mark] = webhookMarks($doors['tenant']);
        $left = [$mark, $redis->get($mark), $redis->ttl($mark)];
        throw new RuntimeException('fixture: the process dies here');
    };
    withQueue($dies, fn () => gatewaySays($doors['dlr'], DELIVERY_REPORT));
    expect($left)->not->toBeNull('no mark while the message is in hand')->and($left[2])->toBeGreaterThan(30)->toBeLessThanOrEqual(60);
    $redis->set($left[0], $left[1], 'EX', 60); // a killed process gives nothing back

    Queue::fake();
    gatewaySays($doors['dlr'], DELIVERY_REPORT)->assertStatus(503)->assertHeader('Retry-After', '60')->assertJsonPath('code', 'webhook_rejected');
    Queue::assertNothingPushed();

    $redis->del($left[0]); // its minute is over
    gatewaySays($doors['dlr'], DELIVERY_REPORT)->assertStatus(202)->assertJsonPath('accepted', true);
    Queue::assertPushed(ProcessDlrJob::class, 1);
    expect($redis->ttl($left[0]))->toBeGreaterThan(290)->toBeLessThanOrEqual(300); // taken: for the whole window
});

it('a message that was taken stays "accepted" when the mark cannot be written any more', function (): void {
    $doors = unsignedDoors();
    $records = &capturedLogsRef();
    $redis = new class(app(RedisFactory::class)) implements RedisFactory
    {
        public bool $down = false;

        public function __construct(private RedisFactory $real) {}

        public function connection($name = null)
        {
            return $this->down ? throw new RedisException('fixture: the cache does not answer') : $this->real->connection($name);
        }
    };
    app()->instance(ReplayGuard::class, new ReplayGuard($redis, 'volatile'));
    $takes = static function () use ($redis): NullQueue {
        $redis->down = true; // from the moment the message goes into the queue

        return new NullQueue;
    };
    withQueue($takes, fn () => gatewaySays($doors['dlr'], DELIVERY_REPORT)->assertStatus(202)->assertJsonPath('accepted', true));

    expect(array_map(static fn (array $r) => $r['context']['security_metric'] ?? null, $records))->toContain('webhook.replay_mark_not_written');
});
