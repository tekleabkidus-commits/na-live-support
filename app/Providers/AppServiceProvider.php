<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Foundation\Tenancy\EmergencyReadOnly;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Auth\Sessions\TenantHint;
use App\Support\Flags\FeatureRegistry;
use App\Support\I18n\TelemetricTranslator;
use App\Support\Queue\DatabaseGate;
use App\Support\Queue\PatientMaintenanceMode;
use App\Support\Queue\PatientRedisConnector;
use App\Support\Rbac\EffectivePermissions;
use App\Support\Rbac\ResolvedEffectivePermissions;
use App\Support\Redis\RenewingPhpRedisConnector;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\QueueManager;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // ADR 0043: every Redis connection is built by a connector whose connections
        // renew a dead client in pipeline() and transaction() too. Under the driver name
        // `phpredis`, so nothing else has to name it.
        $this->callAfterResolving('redis', static function (RedisManager $redis): void {
            $redis->extend('phpredis', fn (): RenewingPhpRedisConnector => new RenewingPhpRedisConnector);
        });

        // ADR 0054: a job whose database is away goes back to its place in the line. Under the driver name
        // `redis`, after Horizon has registered its own.
        $this->callAfterResolving(QueueManager::class, function (QueueManager $queues): void {
            $queues->addConnector('redis', fn (): PatientRedisConnector => new PatientRedisConnector($this->app->make('redis')));
        });
        $this->app->singleton(DatabaseGate::class);

        // Stateless by construction: it reads the CURRENT request from the
        // container on every call and caches nothing, so a long-lived instance
        // cannot serve one request's tenant to the next. See the class docblock
        // for the bug that produced this design.
        // Doc 09 (S09 step 3): one registry instance per process, so the
        // test seam (swap a scripted driver) and the memoized real drivers
        // agree on identity.
        $this->app->singleton(\App\Domain\Ai\Providers\ProviderRegistry::class);

        // Doc 09 seam defaults (S09 step 6): the chatbot is structurally
        // unreachable and no route executes until the owning steps bind the
        // real implementations (step 8: enablement; steps 7/9: executors).
        $this->app->bind(\App\Domain\Ai\Pipeline\ChatbotEnablement::class, \App\Domain\Ai\KillSwitch\SwitchesAndFlags::class); // step 8: switches + scope config (default OFF)
        $this->app->bind(\App\Domain\Ai\Pipeline\RouteExecutor::class, \App\Domain\Ai\Pipeline\RouteDispatcher::class); // steps 7+9: all routes bound
        $this->app->bind(\App\Domain\Ai\Pipeline\FlowStateProvider::class, \App\Domain\Ai\Pipeline\NullFlowState::class); // Doc 05 menus / Doc 12 forms bind theirs

        // Doc 09 seam defaults (S09 step 6): the chatbot is structurally
        // unreachable and no route executes until the owning steps bind the
        // real implementations (step 8: enablement; steps 7/9: executors).
        $this->app->bind(\App\Domain\Ai\Pipeline\ChatbotEnablement::class, \App\Domain\Ai\KillSwitch\SwitchesAndFlags::class); // step 8: switches + scope config (default OFF)
        $this->app->bind(\App\Domain\Ai\Pipeline\RouteExecutor::class, \App\Domain\Ai\Pipeline\RouteDispatcher::class); // steps 7+9: all routes bound
        $this->app->bind(\App\Domain\Ai\Pipeline\FlowStateProvider::class, \App\Domain\Ai\Pipeline\NullFlowState::class); // Doc 05 menus / Doc 12 forms bind theirs

        $this->app->singleton(TenantHint::class, fn (Application $app): TenantHint => new TenantHint($app));
        // Doc 11 FR-16a / EC-08 — P-C6 (S11 step 9b, countersigned 2026-08-30): the SystemReturn port bound to
        // Doc 06's unassignBySystem through its ONE adapter (SystemReturnDoorTest pins the single caller).
        $this->app->bind(\App\Domain\Routing\Rescue\SystemReturn::class, \App\Domain\Routing\Rescue\SystemReturnViaDoc06::class);

        // THE T-05 SEAM (Doc 02 ↔ Doc 03), CLOSED at S19 step 7: the real
        // capability-map resolver replaced the registered-keys stand-in (its
        // class was deleted, as its docblock ordered). TokenScopeGate
        // consumes the interface unchanged.
        $this->app->bind(EffectivePermissions::class, ResolvedEffectivePermissions::class);

        // C-08's fallback chain (user → tenant default → English) with §14's
        // missing-translation telemetry, replacing the stock single-fallback translator.
        // Doc 03 T-02/T-03: enforcement points resolve maps through the
        // provider seam — bound to the CACHED decorator (TTL 10 s + explicit
        // invalidation; R-04 keys bypass); Team/Dept membership is REAL since
        // S11 step 3 (the binding below).
        $this->app->bind(
            \App\Support\Rbac\CapabilityMapProvider::class,
            \App\Support\Rbac\CachedCapabilityMaps::class,
        );
        // Doc 11 (S11 step 3, Packet 3 countersigned): THE REAL MEMBERSHIP SOURCE — the seam
        // fail-closed since S19 is bound; the transition is MembershipTransitionTest's PRE/POST
        // pair; EmptyMembership is the test-only control and must never return here.
        $this->app->bind(
            \App\Support\Rbac\Scopes\MembershipSource::class,
            \App\Domain\Org\Membership\OrgMembership::class,
        );
        // Doc 11 (S11 STOP-A packet): Doc 06's commit-time capacity interface, Doc 11's
        // database-serialized implementation behind it (agent_assignment_stats FOR UPDATE).
        // Doc 11 (S11 step 5/6): the strategy port — ConfiguredStrategy resolves the queue's
        // configured strategy (RR / load / skill) behind it; FirstEligible remains the tiebreak floor.
        $this->app->bind(
            \App\Domain\Routing\Strategies\AssignmentStrategy::class,
            \App\Domain\Routing\Strategies\ConfiguredStrategy::class,   // S11 step 6: RR / load / skill by queue config
        );
        $this->app->bind(
            \App\Domain\Tickets\Assignment\AssignmentCapacity::class,
            \App\Domain\Routing\Capacity\RoutingCapacity::class,
        );
        // N-11 / Doc 11 BR-02: Doc 06's doors ask ONE guard before they move a ticket; Doc 11 binds the rule.
        $this->app->bind(
            \App\Domain\Tickets\Guards\MoveGuard::class,
            \App\Domain\Routing\Rg\RgGuard::class,
        );

        $this->app->extend('translator', function (Translator $translator): TelemetricTranslator {
            $replacement = new TelemetricTranslator($translator->getLoader(), $translator->getLocale());
            $replacement->setFallback($translator->getFallback());

            return $replacement;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Registry #7: every flag in registries/features.php becomes a Pennant
        // definition resolving its registered default (FR-11, ADR 0005).
        $this->app->make(FeatureRegistry::class)->defineAll();
        // One flag is not a stored decision: its truth is on the company's row (Doc 01 FS-03, ADR 0089).
        Feature::define(EmergencyReadOnly::FLAG, static fn (mixed $scope): bool => is_string($scope) && app(EmergencyReadOnly::class)->isOnFor($scope));

        // ADR 0054: no queue worker takes a job while the database is away.
        Event::listen(Looping::class, [DatabaseGate::class, 'looping']);
        Event::listen(JobAttempted::class, [DatabaseGate::class, 'jobAttempted']);
        // Before the command runs: a worker that starts meanwhile asks for maintenance in its first line.
        Event::listen(function (CommandStarting $event): void {
            if (in_array($event->command, ['horizon:work', 'queue:work'], true)) {
                $this->app->extend(MaintenanceMode::class, fn (MaintenanceMode $real): MaintenanceMode => new PatientMaintenanceMode($real, $this->app->make(DatabaseGate::class)));
            }
        });

        // Doc 07 EC-08 (S07 step 5): reconnect storms — the sync endpoint's
        // per-user limiter; 30/min is generous for one client's reconnect
        // loop and mean for a stampede. The client honors 429 with 0-10 s
        // jittered backoff (FR-29/EC-08; the client half is step 13).
        // afterResolving, NEVER RateLimiter::for() here — a facade call in
        // boot() resolves the limiter early and silently orphans
        // FortifyServiceProvider's own afterResolving registrations (auth-ip
        // et al.) — found by DeviceRegistrationTest going 500 on exactly
        // that, the trap Fortify's docblock warns about.
        $this->callAfterResolving(
            \Illuminate\Cache\RateLimiter::class,
            function (\Illuminate\Cache\RateLimiter $limiter): void {
                $limiter->for('inbox-sync', function (\Illuminate\Http\Request $request): \Illuminate\Cache\RateLimiting\Limit {
                    $by = $request->user()?->getAuthIdentifier();

                    return \Illuminate\Cache\RateLimiting\Limit::perMinute(30)
                        ->by(is_scalar($by) ? (string) $by : (string) $request->ip());
                });
                // ADR 0086: many phones share one address of a mobile network, so the limit is for robots, not for readers.
                $limiter->for('customer-page', static fn (\Illuminate\Http\Request $request): \Illuminate\Cache\RateLimiting\Limit => \Illuminate\Cache\RateLimiting\Limit::perMinute(120)
                    ->by('customer-page:'.(string) $request->ip())
                    ->response(static fn (\Illuminate\Http\Request $request, array $headers): \Symfony\Component\HttpFoundation\Response => \App\Http\Controllers\CustomerPageController::busy($request, $headers)));
            },
        );

        // Doc 03 EC-08: rbac.four_eyes refuses to ENABLE without ≥2
        // approval-rights holders — the deadlock guard, on the write path.
        \App\Support\Settings\SettingsRepository::registerWriteGuard(
            'rbac.four_eyes',
            function (mixed $value): void {
                if ($value === true) {
                    $this->app->make(\App\Domain\Rbac\FourEyes::class)->assertCanEnable();
                }
            },
        );

        // Doc 03 T-01/FS-03: boot-time DB-grants ⊆ catalog check — orphans
        // logged and ignored, never enforced. Skipped under the test harness
        // (each test boots a fresh app; the FS-03 suite drives run() directly)
        // — under Octane this is genuine once-per-worker boot work.
        if (! $this->app->runningUnitTests()) {
            $this->app->make(\App\Support\Rbac\CatalogBootCheck::class)->run();
        }

        // Doc 02 FR-18/FR-19: Sanctum runs on the platform's tenant-scoped,
        // UUIDv7 token model — the stock model is tenant-blind and bigint-keyed
        // (see the personal_access_tokens migration for the full argument).
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // The guard-layer belt behind the resolve_api_token door: the door has
        // already refused revoked tokens and disabled owners with FR-20's
        // codes, but the guard must not ACCEPT what the door would refuse if
        // the two ever disagree (BR-04's per-request backstop, second layer).
        Sanctum::authenticateAccessTokensUsing(
            static function (mixed $accessToken, bool $isValid): bool {
                if (! $accessToken instanceof PersonalAccessToken) {
                    return false;
                }

                $owner = $accessToken->tokenable;

                return $isValid
                    && ! $accessToken->isRevoked()
                    && $owner instanceof User
                    && ! $owner->isDisabled();
            },
        );
    }
}
