<?php

declare(strict_types=1);

namespace App\Domain\Ai\Orchestrator;

use App\Domain\Ai\Config\ConfigVersions;
use App\Domain\Ai\Guards\NonFixturePayloadRefused;
use App\Domain\Ai\KillSwitch\KillSwitches;
use App\Domain\Ai\KillSwitch\SwitchScope;
use App\Domain\Ai\Providers\AllProvidersExhausted;
use App\Domain\Ai\Providers\CircuitBreaker;
use App\Domain\Ai\Providers\ProviderDriver;
use App\Domain\Ai\Providers\ProviderHealth;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Domain\Ai\Providers\ProviderResponse;
use App\Domain\Ai\Providers\TranscribesAudio;
use App\Domain\Ai\Quota\AiQuotaExhausted;
use App\Domain\Ai\Quota\AiQuotaGate;
use RuntimeException;
use Throwable;

/**
 * T-01: the orchestrator — typed task execution over the provider seam with
 * the fallback-chain executor and per-provider circuit breakers.
 *
 * Routing: the tenant's PUBLISHED provider_routing config (FR-02, zero
 * deploy) or config/ai.php's default seed. Every provider in the chain is
 * tried in order; an open breaker skips; a failure records and falls
 * through; all exhausted throws AllProvidersExhausted (degraded mode — the
 * step-8 ladder's trigger). Decision logging joins at step 4 (the writer
 * wraps execute()); queueing is the callers' (FR-03: every task call is a
 * queued job on the ai family — the jobs land with their steps).
 *
 * THE SWITCHES (FR-18, AC-08) are asked HERE, for every call that names its
 * SwitchScope: before the call, and again when the answer is there — an answer
 * that was overtaken by a switch never reaches the caller (SurfaceSwitchedOff). The few calls that
 * name none are listed, with the reason, in SwitchesObeyedTest.
 */
final class AiOrchestrator
{
    /** ADR 0018's model; the column is vector(1024) (ADR 0015). */
    public const EMBEDDING_DIMENSIONS = 1024;

    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly CircuitBreaker $breaker,
        private readonly ConfigVersions $configs,
        private readonly AiQuotaGate $quota,
        private readonly ProviderHealth $health,
        private readonly KillSwitches $switches,
    ) {}

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @return array{response: ProviderResponse, provider: string, model: string, latency_ms: int}
     */
    public function execute(string $task, array $messages, ?SwitchScope $scope = null): array
    {
        return $this->run($task, $messages, null, $scope);
    }

    /**
     * T-04: the same chain, breakers, quota gate and metering — with the
     * provider's deltas relayed to $onDelta as they arrive. A hop that fails
     * MID-STREAM falls through to the next provider exactly like a failed
     * complete(); the relay's consumer restarts its card from the new hop's
     * deltas (the card is a draft — nothing was sent).
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @param  callable(string): void  $onDelta
     * @return array{response: ProviderResponse, provider: string, model: string, latency_ms: int}
     */
    public function executeStreaming(string $task, array $messages, callable $onDelta, ?SwitchScope $scope = null): array
    {
        return $this->run($task, $messages, $onDelta, $scope);
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @param  callable(string): void|null  $onDelta
     * @return array{response: ProviderResponse, provider: string, model: string, latency_ms: int}
     */
    private function run(string $task, array $messages, ?callable $onDelta, ?SwitchScope $scope): array
    {
        if ($scope === null) {
            return $this->call($task, $messages, $onDelta);
        }
        $this->switches->demand($scope);
        try {
            return $this->call($task, $messages, $onDelta);
        } finally {
            $this->switches->demand($scope); // also after a failed call: the caller has a way out for that too
        }
    }

    /**
     * ADR 0088: a task that looks at ONE picture. The picture travels as a data address in the request itself, so no
     * provider ever gets a link into our storage.
     *
     * @return array{response: ProviderResponse, provider: string, model: string, latency_ms: int}
     */
    public function executeImage(string $task, string $instruction, string $jpeg, string $label): array
    {
        return $this->ask($task, static fn (ProviderDriver $driver, string $model, array $definition): ProviderResponse => $driver->complete([
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $instruction],
                ['role' => 'user', 'content' => [
                    ['type' => 'text', 'text' => trim('The photo from the customer. '.$label)],
                    ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode($jpeg)]],
                ]],
            ],
            'max_tokens' => $definition['max_tokens'],
            'temperature' => 0,
        ]));
    }

    /**
     * ADR 0088: a task that listens to ONE voice message. A provider that names no tokens is counted by the length of
     * the sound, so the daily budget holds here too (NFR-06).
     *
     * @return array{response: ProviderResponse, provider: string, model: string, latency_ms: int}
     */
    public function executeAudio(string $task, string $bytes, string $name, int $seconds, string $label): array
    {
        return $this->ask($task, static function (ProviderDriver $driver, string $model) use ($bytes, $name, $seconds, $label): ProviderResponse {
            if (! $driver instanceof TranscribesAudio) {
                throw new RuntimeException('this provider cannot write down sound');
            }
            $heard = $driver->transcribe(['model' => $model, 'file' => ['name' => $name, 'label' => $label, 'bytes' => $bytes]]);

            return $heard->tokensIn + $heard->tokensOut > 0 ? $heard : new ProviderResponse(
                $heard->content, $seconds * config()->integer('ai.media.tokens_per_audio_second'), 0, ['usage_missing' => true] + $heard->raw,
            );
        });
    }

    /** Is there a provider for this tier that may be asked at all? False is a state of the installation, not an outage. */
    public function serves(string $tier): bool
    {
        return array_filter($this->routingFor($tier), fn (array $hop): bool => ! $this->providers->switchedOff($hop['provider'])) !== [];
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @param  callable(string): void|null  $onDelta
     * @return array{response: ProviderResponse, provider: string, model: string, latency_ms: int}
     */
    private function call(string $task, array $messages, ?callable $onDelta): array
    {
        return $this->ask($task, static function (ProviderDriver $driver, string $model, array $definition) use ($messages, $onDelta): ProviderResponse {
            $request = [
                'model' => $model,
                'messages' => $messages,
                'max_tokens' => $definition['max_tokens'],
                'temperature' => $definition['tier'] === 'fast' ? 0 : 0.3,
            ];

            return $onDelta === null ? $driver->complete($request) : $driver->stream($request, $onDelta);
        });
    }

    /**
     * @param  callable(ProviderDriver, string, array{tier: string, max_tokens: int, timeout_s: int, retries: int, customer_visible: bool}): ProviderResponse  $request
     * @return array{response: ProviderResponse, provider: string, model: string, latency_ms: int}
     */
    private function ask(string $task, callable $request): array
    {
        $definition = TaskCatalog::definition($task);

        // NFR-06/EC-12: the quota gate runs BEFORE any provider call (SEC-05's
        // posture). Sabotage #12 moves this below the call.
        if ($this->quota->admit() === 'exhausted') {
            throw new AiQuotaExhausted('daily AI token quota exhausted (reserve mode) — route to a human (EC-12)');
        }

        $chain = $this->routingFor($definition['tier']);
        $lastFailure = null;

        foreach ($chain as $hop) {
            $provider = $hop['provider'];
            $model = $hop['model'];

            if ($this->breaker->isOpen($provider)) {
                continue;
            }

            $started = microtime(true);

            try {
                $response = $request($this->providers->driver($provider, $definition['timeout_s']), $model, $definition);

                $this->breaker->recordSuccess($provider);
                $this->health->observe($provider, 'healthy');
                // T-07: ACTUAL tokens accumulate post-call (the reconciled counter).
                $this->quota->record($response->tokensIn + $response->tokensOut);

                return [
                    'response' => $response,
                    'provider' => $provider,
                    'model' => $model,
                    'latency_ms' => (int) round((microtime(true) - $started) * 1000),
                ];
            } catch (NonFixturePayloadRefused $refused) {
                // S09 step 10 finding: the NON-PRODUCTION egress guard's
                // refusal is NOT a provider failure — it must neither trip
                // the breaker nor publish a health transition (one untagged
                // payload in staging would otherwise open the real
                // provider's breaker for everyone). It propagates as itself.
                throw $refused;
            } catch (Throwable $failure) {
                $this->breaker->recordFailure($provider);
                // FS-01: a TRIPPED provider = degraded (a failure below the
                // trip threshold is not a transition — nothing publishes).
                if ($this->breaker->isOpen($provider)) {
                    $this->health->observe($provider, 'degraded');
                }
                $lastFailure = $failure;
            }
        }

        // FS-01: the chain is exhausted — DOWN for this tenant; the caller
        // bypasses to handoff within the same message turn (§12).
        foreach ($chain as $hop) {
            $this->health->observe($hop['provider'], 'down');
        }

        throw new AllProvidersExhausted(
            'every provider in the chain failed or sits tripped (T-01 degraded mode)',
            // Asked of the settings, not of $lastFailure: once the breakers are open there is none.
            switchedOff: $chain !== [] && array_filter($chain, fn (array $hop): bool => ! $this->providers->switchedOff($hop['provider'])) === [],
            previous: $lastFailure,
        );
    }

    /**
     * T-05: embeddings through the same seam (ADR 0018's sidecar is just a
     * provider on the 'embeddings' tier) — same guard, same breakers, same
     * quota accounting.
     *
     * @param  list<string>  $inputs
     * @return list<list<float>>
     */
    public function executeEmbeddings(array $inputs, ?SwitchScope $scope = null): array
    {
        if ($scope === null) {
            return $this->embed($inputs);
        }
        $this->switches->demand($scope);
        try {
            return $this->embed($inputs);
        } finally {
            $this->switches->demand($scope);
        }
    }

    /**
     * @param  list<string>  $inputs
     * @return list<list<float>>
     */
    private function embed(array $inputs): array
    {
        if ($this->quota->admit() === 'exhausted') {
            throw new AiQuotaExhausted('daily AI token quota exhausted (reserve mode) — no embeddings (EC-12)');
        }

        $chain = $this->embeddingsChain();
        if ($chain === []) {
            throw new EmbeddingsNotConfigured('no embeddings service is set (AI_EMBEDDINGS_BASE_URL) — search by words serves (ADR 0087)');
        }

        $lastFailure = null;
        foreach ($chain as $hop) {
            if ($this->breaker->isOpen($hop['provider'])) {
                continue;
            }
            try {
                $response = $this->providers->driver($hop['provider'], 30)->embeddings([
                    'model' => $hop['model'],
                    'input' => $inputs,
                ]);
                foreach ($response->vectors as $vector) {
                    if (count($vector) !== self::EMBEDDING_DIMENSIONS) {
                        throw new RuntimeException(sprintf('the embeddings service answered with %d numbers instead of %d: another model (ADR 0018)', count($vector), self::EMBEDDING_DIMENSIONS));
                    }
                }
                $this->breaker->recordSuccess($hop['provider']);
                $this->quota->record($response->tokensIn);

                return $response->vectors;
            } catch (NonFixturePayloadRefused $refused) {
                throw $refused; // the guard's refusal is not an outage (see run())
            } catch (Throwable $failure) {
                $this->breaker->recordFailure($hop['provider']);
                $lastFailure = $failure;
            }
        }

        throw new AllProvidersExhausted('every embeddings provider failed or sits tripped', previous: $lastFailure);
    }

    /** Can text be turned into vectors here at all? False is a state of this installation, not an outage (ADR 0087). */
    public function embeddingsConfigured(): bool
    {
        return $this->embeddingsChain() !== [];
    }

    /** @return list<array{provider: string, model: string}> */
    private function embeddingsChain(): array
    {
        return array_values(array_filter($this->routingFor('embeddings'), fn (array $hop): bool => $this->providers->configured($hop['provider'])));
    }

    /**
     * The resolved chain for a tier (published provider_routing, else the
     * seed) — read-only; the Supervisor's FS-01 pause consults it.
     *
     * @return list<array{provider: string, model: string}>
     */
    public function chainFor(string $tier): array
    {
        return $this->routingFor($tier);
    }

    /** @return list<array{provider: string, model: string}> */
    private function routingFor(string $tier): array
    {
        $published = $this->configs->published('provider_routing', 'default');

        $routing = null;
        if ($published !== null) {
            $decoded = json_decode($published->payload, true);
            if (is_array($decoded) && is_array($decoded[$tier] ?? null)) {
                $routing = $decoded[$tier];
            }
        }

        if ($routing === null) {
            $seed = config("ai.default_routing.{$tier}", []);
            $routing = is_array($seed) ? $seed : [];
        }

        $chain = [];
        foreach ($routing as $hop) {
            if (is_array($hop) && is_string($hop['provider'] ?? null) && is_string($hop['model'] ?? null)) {
                $chain[] = ['provider' => $hop['provider'], 'model' => $hop['model']];
            }
        }

        return $chain;
    }
}
