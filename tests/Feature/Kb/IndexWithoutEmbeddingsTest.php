<?php

declare(strict_types=1);

use App\Domain\Ai\Copilot\TicketSummaryEmbedder;
use App\Domain\Ai\Guards\FixturesOnlyEgress;
use App\Domain\Ai\Orchestrator\AiOrchestrator;
use App\Domain\Ai\Orchestrator\EmbeddingsNotConfigured;
use App\Domain\Ai\Providers\CircuitBreaker;
use App\Domain\Ai\Providers\FakeDriver;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Domain\Ai\Providers\ProviderResponse;
use App\Domain\Ai\Retrieval\HybridRetriever;
use App\Domain\Kb\Publish\PublishPipeline;
use App\Jobs\Kb\KbIndexMaintenanceConsumer;
use App\Jobs\Kb\RefreshKbIndex;
use App\Support\Operations\Check;
use App\Support\Operations\Finding;
use App\Support\Operations\ServiceChecks;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/KbSceneHelpers.php';

/*
| ADR 0087 (Doc 10 FR-13 / FS-01, Doc 09 T-05 / FS-02, ADR 0018): an installation without an embeddings service, as
| the managed host is, publishes and finds articles by their words, and gets the vectors when a service is set.
*/

function withoutEmbeddings(): void
{
    config(['ai.providers.local-embeddings.base_url' => '', 'ai.default_routing.embeddings' => [['provider' => 'local-embeddings', 'model' => 'bge-m3']]]);
}

/** A service that answers $answers times and is away after that. */
function embeddingsThatAnswer(int $answers, int $dimensions = 1024): FakeDriver
{
    $driver = new FakeDriver(new FixturesOnlyEgress);
    for ($i = 0; $i < $answers; $i++) {
        $driver->queue(new ProviderResponse('', 0, 0, [], [array_replace(array_fill(0, $dimensions, 0.0), [$i => 1.0])]));
    }
    app(ProviderRegistry::class)->swap('fake-embed', $driver);
    config(['ai.default_routing.embeddings' => [['provider' => 'fake-embed', 'model' => 'e']]]);

    return $driver;
}

/** @return array{article_id: string, variant_id: string} an article as staff publish it; the index job has not run */
function publishedArticle(array $s, string $title, string $text, string $audience = 'public'): array
{
    $article = kbArticle($s, $title, $audience);
    $url = 'https://localhost/admin/kb/variants/'.$article['variant_id'];
    test()->actingAs($s['admin'], 'staff')->putJson($url.'/working-copy', ['content' => ['blocks' => [['type' => 'paragraph', 'text' => $text]]]])->assertOk();
    test()->actingAs($s['admin'], 'staff')->postJson($url.'/publish')->assertOk();
    bindTenant($s['tenant']);

    return $article;
}

function indexPublished(string $variantId): void
{
    $row = DB::table('outbox')->where('name', 'kb.article.published')->where('payload->variant_id', $variantId)->orderByDesc('id')->first();
    DB::table('events')->insertOrIgnore(['id' => $row->id, 'tenant_id' => $row->tenant_id, 'name' => $row->name, 'schema_version' => $row->schema_version ?? 1, 'payload' => $row->payload]);
    (new KbIndexMaintenanceConsumer($row->id))->handle(app(PublishPipeline::class));
}

/** @return object{index_status: string, serving: int, vectors: int} */
function indexState(string $variantId): object
{
    return DB::selectOne(<<<'SQL'
        SELECT v.index_status, count(c.id) FILTER (WHERE c.retrievable) AS serving, count(c.embedding) FILTER (WHERE c.retrievable) AS vectors
          FROM kb_article_variants v LEFT JOIN kb_chunks c ON c.variant_id = v.id WHERE v.id = ? GROUP BY v.id, v.index_status
        SQL, [$variantId]);
}

/** @return array{0: string, 1: string} */
function meaningSearchLine(): array
{
    $check = collect(app(ServiceChecks::class)->outside())->first(static fn (Check $check): bool => $check->name === 'AI: search by meaning');
    try {
        return ['OK', ($check->probe)()];
    } catch (Finding $finding) {
        return [$finding->isProblem ? 'PROBLEM' : 'WARNING', $finding->getMessage()];
    }
}

it('publishes an article into the index without a service, asks nobody, and finds it by any word of a question', function (): void {
    Http::fake();
    withoutEmbeddings();
    $s = kbScene();
    $deposit = publishedArticle($s, '[FIXTURE] Deposits', '[FIXTURE] Telebirr deposits settle within thirty minutes.');
    $cashout = publishedArticle($s, '[FIXTURE] Cashout', '[FIXTURE] Cashout closes when the last leg of an accumulator starts.');
    $staff = publishedArticle($s, '[FIXTURE] Disputes', '[FIXTURE] Telebirr disputes above the limit go to finance.', 'internal');
    foreach ([$deposit, $cashout, $staff] as $article) {
        indexPublished($article['variant_id']);
        expect(indexState($article['variant_id']))->index_status->toBe('current')->vectors->toBe(0)->serving->toBeGreaterThan(0);
    }

    $refs = static fn (string $question, bool $internal = false): array => array_values(array_unique(array_column(app(HybridRetriever::class)->retrieve($question, ['en'], $internal)['chunks'], 'article_ref')));
    // Most words of a real question stand in no article. "when", "the" and "is" stand in many.
    expect($refs('Please tell me when the money from Telebirr is visible, thirty minutes already!'))->toBe([$deposit['article_id']])
        ->and($refs('when is the'))->toBe([])
        ->and($refs("odds ' & | ! :* \\"))->toBe([])
        ->and($refs('Telebirr disputes', true)[0])->toBe($staff['article_id'])
        ->and(app(HybridRetriever::class)->retrieve('cashout', ['en'])['degraded'])->toBeTrue()
        ->and(app(CircuitBreaker::class)->isOpen('local-embeddings'))->toBeFalse();
    Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), 'embeddings'));
    expect(fn () => app(AiOrchestrator::class)->executeEmbeddings(['[FIXTURE] x']))->toThrow(EmbeddingsNotConfigured::class);

    bindTenant(createTenant());
    expect($refs('Telebirr deposits'))->toBe([]);
});

it('has nothing to do for the hourly job while there is no service, and brings the vectors when one is set', function (): void {
    withoutEmbeddings();
    $s = kbScene();
    $article = publishedArticle($s, '[FIXTURE] Deposits', '[FIXTURE] Telebirr deposits settle within thirty minutes.');
    indexPublished($article['variant_id']);
    expect(RefreshKbIndex::waiting(false))->toBe([]);

    $service = embeddingsThatAnswer(10);
    expect(array_column(RefreshKbIndex::waiting(true), 'id'))->toBe([$article['variant_id']]);
    (new RefreshKbIndex)->handle(app(PublishPipeline::class), app(AiOrchestrator::class));
    $state = indexState($article['variant_id']);
    expect($state->vectors)->toBe($state->serving)->toBeGreaterThan(0)
        ->and($state->index_status)->toBe('current');

    $asked = count($service->seen);
    (new RefreshKbIndex)->handle(app(PublishPipeline::class), app(AiOrchestrator::class));
    expect(count($service->seen))->toBe($asked)->and(RefreshKbIndex::waiting(true))->toBe([]);
});

it('keeps an article by its words when the new service is away, and stops at the first one', function (): void {
    withoutEmbeddings();
    $s = kbScene();
    $articles = [publishedArticle($s, '[FIXTURE] One', '[FIXTURE] Telebirr one.'), publishedArticle($s, '[FIXTURE] Two', '[FIXTURE] Telebirr two.')];
    foreach ($articles as $article) {
        indexPublished($article['variant_id']);
    }

    $service = embeddingsThatAnswer(0);
    (new RefreshKbIndex)->handle(app(PublishPipeline::class), app(AiOrchestrator::class));
    expect(collect($articles)->map(fn (array $a): string => indexState($a['variant_id'])->index_status)->sort()->values()->all())->toBe(['current', 'pending'])
        ->and(indexState($articles[0]['variant_id'])->serving)->toBeGreaterThan(0)
        ->and(indexState($articles[1]['variant_id'])->serving)->toBeGreaterThan(0)
        ->and(count(app(HybridRetriever::class)->retrieve('Telebirr', ['en'])['chunks']))->toBeGreaterThan(1);
});

it('drains an article that an outage left pending, after a quarter of an hour', function (): void {
    embeddingsThatAnswer(0);
    $s = kbScene();
    $article = publishedArticle($s, '[FIXTURE] Deposits', '[FIXTURE] Telebirr deposits settle within thirty minutes.');
    expect(fn () => indexPublished($article['variant_id']))->toThrow(RuntimeException::class, 'not swapped')
        ->and(indexState($article['variant_id'])->index_status)->toBe('pending')
        ->and(RefreshKbIndex::waiting(true))->toBe([]);

    DB::table('kb_article_variants')->where('id', $article['variant_id'])->update(['updated_at' => DB::raw("clock_timestamp() - interval '16 minutes'")]);
    embeddingsThatAnswer(10);
    (new RefreshKbIndex)->handle(app(PublishPipeline::class), app(AiOrchestrator::class));
    expect(indexState($article['variant_id']))->index_status->toBe('current')->serving->toBeGreaterThan(0);
});

it('puts an article that fails for its own reason at the end of the line, so that the others get their turn', function (): void {
    withoutEmbeddings();
    $s = kbScene();
    $articles = [publishedArticle($s, '[FIXTURE] One', '[FIXTURE] Telebirr one.'), publishedArticle($s, '[FIXTURE] Two', '[FIXTURE] Telebirr two.')];
    foreach ($articles as $i => $article) {
        DB::table('kb_article_variants')->where('id', $article['variant_id'])->update(['index_status' => 'pending', 'updated_at' => DB::raw('clock_timestamp() - interval \''.(40 - $i).' minutes\'')]);
    }

    PublishPipeline::$killAfterStage = 'chunk';
    (new RefreshKbIndex)->handle(app(PublishPipeline::class), app(AiOrchestrator::class));
    expect(array_column(RefreshKbIndex::waiting(false), 'id'))->toBe([$articles[1]['variant_id']]);
});

it('asks once an hour for each company that has an article waiting, and for no other', function (): void {
    embeddingsThatAnswer(0);
    $ids = [];
    foreach (['waits', 'has nothing'] as $kind) {
        $s = kbScene();
        $ids[$kind] = $s['tenant_id'];
        $article = publishedArticle($s, '[FIXTURE] Deposits', '[FIXTURE] Telebirr deposits settle.');
        $kind === 'waits' && DB::table('kb_article_variants')->where('id', $article['variant_id'])->update(['updated_at' => DB::raw("clock_timestamp() - interval '16 minutes'")]);
    }
    commitFixtures();
    $queue = app('queue');
    Queue::fake([RefreshKbIndex::class]);

    try {
        expect(asPlatformWorker(fn (): int => Artisan::call('kb:index-refresh')))->toBe(0);
        $asked = Queue::pushed(RefreshKbIndex::class)->map(static fn (RefreshKbIndex $job): ?string => $job->tenantId)->all();
        expect($asked)->toContain($ids['waits'])->not->toContain($ids['has nothing']);

        // And as the worker runs it: with nothing bound but what the job brings along.
        withoutEmbeddings();
        $job = Queue::pushed(RefreshKbIndex::class)->first(static fn (RefreshKbIndex $job): bool => $job->tenantId === $ids['waits']);
        Queue::swap($queue);
        asPlatformWorker(static fn () => dispatch_sync($job));
        expect(DB::connection('pgsql_platform')->table('kb_article_variants')->where('tenant_id', $ids['waits'])->value('index_status'))->toBe('current');
    } finally {
        cleanupTenants(array_values($ids));
    }
});

it('takes no vectors from another model', function (): void {
    embeddingsThatAnswer(1, 768);
    $s = kbScene();
    $article = publishedArticle($s, '[FIXTURE] Deposits', '[FIXTURE] Telebirr deposits settle.');
    expect(fn () => indexPublished($article['variant_id']))->toThrow(RuntimeException::class, 'not swapped');
    embeddingsThatAnswer(1, 768);
    expect(app(HybridRetriever::class)->retrieve('[FIXTURE] deposits', ['en'])['degraded'])->toBeTrue();
});

it('pays for no ticket summary that could not be used', function (): void {
    [, $tenantId, $conversation] = copilotScene();
    DB::table('tickets')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $conversation->identifier(), 'customer_id' => $conversation->customer_id, 'number' => random_int(1, 2_000_000_000), 'status' => 'resolved', 'priority' => 'normal', 'source' => 'agent']);
    copilotCustomerMessage($tenantId, $conversation, '[FIXTURE] my deposit did not arrive');
    $driver = copilotDriver();
    withoutEmbeddings();

    expect(app(TicketSummaryEmbedder::class)->run())->embedded->toBe(0)->skipped->toBeGreaterThan(0)
        ->and($driver->seen)->toBe([]);
});

it('says in ops:doctor what is missing, and only when AI is allowed', function (): void {
    withoutEmbeddings();
    config(['egress.mode' => 'app', 'egress.off' => ['ai', 'sms']]);
    expect(meaningSearchLine())->toBe(['OK', 'not set up, and not needed while AI is off']);
    config(['egress.off' => ['sms']]);
    expect(meaningSearchLine()[0])->toBe('WARNING')
        ->and(meaningSearchLine()[1])->toContain('AI_EMBEDDINGS_BASE_URL')->toContain('same words');

    config(['egress.mode' => 'proxy', 'ai.providers.local-embeddings.base_url' => 'http://embeddings.fixture/v1', 'ai.providers.local-embeddings.key' => 'fixture-key']);
    foreach ([[1024, 200, 'OK', 'right model size'], [768, 200, 'WARNING', 'another model'], [1024, 401, 'WARNING', 'AI_EMBEDDINGS_KEY']] as [$size, $code, $status, $words]) {
        Http::swap(new Illuminate\Http\Client\Factory);
        app()->forgetInstance(ProviderRegistry::class);
        Http::fake(['embeddings.fixture/v1/embeddings' => Http::response(['data' => [['index' => 0, 'embedding' => array_fill(0, $size, 0.1)]], 'usage' => ['prompt_tokens' => 1]], $code)]);
        expect(meaningSearchLine()[0])->toBe($status, $words)->and(meaningSearchLine()[1])->toContain($words);
        Http::assertSent(static fn ($request): bool => $request->hasHeader('Authorization', 'Bearer fixture-key'));
    }
});

it('says it on the Providers page', function (): void {
    [$tenant] = copilotScene();
    $admin = kbActor(['ai.providers.manage']);
    foreach ([['', false], ['http://embeddings.fixture/v1', true]] as [$address, $on]) {
        config(['ai.default_routing.embeddings' => [['provider' => 'local-embeddings', 'model' => 'bge-m3']], 'ai.providers.local-embeddings.base_url' => $address]);
        bindTenant($tenant);
        $this->actingAs($admin, 'staff')->get('https://localhost/admin/ai/providers')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Ai/Providers', shouldExist: false)->where('meaning_search', $on));
    }
});
