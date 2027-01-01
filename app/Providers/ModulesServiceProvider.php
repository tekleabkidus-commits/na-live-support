<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Branding\Assets\BrandAssets;
use App\Domain\Branding\BrandingRefused;
use App\Domain\Branding\Checks\LookChecks;
use App\Domain\Branding\Checks\ThemeChecks;
use App\Domain\Branding\Senders\DnsRecords;
use App\Domain\Branding\Senders\SystemDns;
use App\Domain\Branding\ThemePublisher;
use App\Domain\Modules\ModuleCatalog;
use App\Domain\Notifications\RoleDefaults;
use App\Domain\Settings\ListShape;
use App\Domain\Settings\PendingChanges;
use App\Domain\Settings\SettingsWriter;
use App\Domain\Settings\SignInPlaces;
use App\Domain\Settings\Transfer\TransferRefused;
use App\Domain\Settings\Transfer\Transfers;
use App\Domain\Settings\WorkspacePlace;
use App\Domain\Translations\TextHits;
use App\Models\User;
use App\Support\Flags\TenantFlagDriver;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Illuminate\Support\ServiceProvider;
use Laravel\Pennant\FeatureManager;
use RuntimeException;

/** Doc 16: Pennant on the company's own switch table (T-06), and what a changed setting carries with it (FR-08, SEC-01). */
final class ModulesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ModuleCatalog::class);

        // Before AppServiceProvider::boot() defines the flags: defining resolves the store.
        $this->app->afterResolving(FeatureManager::class, static function (FeatureManager $manager): void {
            $manager->extend('tenant', fn (): TenantFlagDriver => new TenantFlagDriver);
            // A question that names no scope is about the company the request or job belongs to,
            // never about the person signed in (FeatureRegistry's rule 2, now for every caller).
            $manager->resolveScopeUsing(static fn (): ?string => app(TenantContext::class)->tenantIdOrNull());
        });

        $this->app->bind(DnsRecords::class, SystemDns::class);
        $this->app->bind(LookChecks::class, ThemeChecks::class);
        // The pictures of a look lie where every other file lies, sealed the same way (Doc 04).
        $this->app->when(BrandAssets::class)->needs('$disk')->giveConfig('media.disk');
        $this->app->when(BrandAssets::class)->needs('$sse')->giveConfig('media.sse');

        $this->app->scoped(TextHits::class); // one count for a request, however often a text is shown in it
    }

    public function boot(): void
    {
        SettingsRepository::registerWriteGuard('ai.qa.rubric', ListShape::criteria(...));
        SettingsRepository::registerWriteGuard('kb.review.checklist', ListShape::lines(...));
        SettingsRepository::registerWriteGuard('sms.stop_words', ListShape::words(...));
        SettingsRepository::registerWriteEffect('tenant.display_timezone', static function (mixed $old, mixed $new, ?string $actorId): void {
            if (is_string($old) && is_string($new)) {
                app(WorkspacePlace::class)->zoneMoved($old, $new, $actorId);
            }
        });
        SettingsRepository::registerWriteEffect('tenant.default_language', static function (mixed $old, mixed $new): void {
            if (is_string($new)) {
                app(WorkspacePlace::class)->languageMoved($new);
            }
        });
        PendingChanges::applyWith('setting.change', static function (array $payload, User $by): array {
            /** @var array<string, mixed> $payload */
            return app(SettingsWriter::class)->applyApproved($payload, $by); // asked for here, so it belongs to the request that agrees
        });
        PendingChanges::applyWith('notification.mandate', static function (array $payload, User $by): array {
            $text = static fn (string $key): string => Scalar::text($payload[$key] ?? '');
            app(RoleDefaults::class)->mandate($text('role'), $text('family'), $text('channel'), ($payload['mandated'] ?? false) === true, $text('reason'), $by, ($payload['was'] ?? false) === true);

            return [];
        });
        PendingChanges::applyWith('role.places', static function (array $payload, User $by): array {
            $places = array_values(array_filter((array) ($payload['places'] ?? []), is_string(...)));
            app(SignInPlaces::class)->put(Scalar::text($payload['role'] ?? ''), $places, $by, was: array_values(array_filter((array) ($payload['was'] ?? []), is_string(...))));

            return [];
        });
        PendingChanges::applyWith('config.import', static function (array $payload, User $by): array {
            try {
                app(Transfers::class)->begin(Scalar::text($payload['transfer'] ?? ''), $by);
            } catch (TransferRefused $refused) {
                throw new RuntimeException($refused->sentence(), previous: $refused);
            }

            return [];
        });
        foreach (['branding.publish', 'branding.rollback'] as $action) {
            PendingChanges::applyWith($action, static function (array $payload, User $by) use ($action): array {
                try {
                    /** @var array<string, mixed> $payload */
                    return app(ThemePublisher::class)->applyApproved($action, $payload, $by);
                } catch (BrandingRefused $refused) {
                    throw new RuntimeException($refused->sentence(), previous: $refused); // the person who agreed reads why it was not made
                }
            });
        }
    }
}
