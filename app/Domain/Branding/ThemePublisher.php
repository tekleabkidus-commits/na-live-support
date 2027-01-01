<?php

declare(strict_types=1);

namespace App\Domain\Branding;

use App\Domain\Branding\Checks\LookChecks;
use App\Domain\Branding\Emails\EmailTemplates;
use App\Domain\Settings\CompanyName;
use App\Domain\Settings\PendingChanges;
use App\Domain\Translations\Languages;
use App\Events\Webchat\WidgetConfigPush;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The only writer of a published look (Doc 16 FR-03, FR-04, BR-02, SEC-01; B7-S19, B7-S20). A rollback
 * is a publish of an earlier version: the same checks, the same second person, the same entry. The
 * list of versions only grows.
 *
 * The checks run here, inside the act, and not only on the page. When they cannot run, nothing is
 * published: a gate that opens because its guard is away is no gate.
 *
 * @phpstan-import-type Payload from ThemePayload
 */
final class ThemePublisher
{
    public function __construct(
        private readonly ThemeStore $themes,
        private readonly LookChecks $checks,
        private readonly PendingChanges $pending,
        private readonly SettingsRepository $settings,
        private readonly CompanyName $company,
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly EventPublisher $events,
        private readonly Languages $languages,
    ) {}

    /**
     * @param  string  $draftId  the draft the person looked at, and in which state: a draft that was
     * @param  int  $revision  thrown away and begun again counts from one again
     * @return array{state: 'published'|'waiting', version: int}
     *
     * @throws BrandingRefused
     */
    public function publish(string $draftId, int $revision, User $by): array
    {
        $draft = $this->draftAt($draftId, $revision);
        $changes = ThemePayload::differences($draft, $this->themes->live()['payload']);
        if ($changes === []) {
            throw new BrandingRefused('nothing_changed');
        }
        $this->mustPass($draft);
        $next = $this->themes->live()['version'] + 1;
        if ($this->pending->needed()) {
            $this->pending->ask('branding.publish', ['draft' => $draftId, 'revision' => $revision, 'live' => $next - 1], ['version' => (string) $next], $by);

            return ['state' => 'waiting', 'version' => $next];
        }

        return ['state' => 'published', 'version' => $this->write($draft, 'publish', null, $by, [$draftId, $revision])];
    }

    /**
     * @return array{state: 'published'|'waiting', version: int}
     *
     * @throws BrandingRefused
     */
    public function rollback(int $version, User $by): array
    {
        $payload = $this->themes->version($version) ?? throw new BrandingRefused('no_version', status: 404);
        if ($version === $this->themes->live()['version']) {
            throw new BrandingRefused('already_live');
        }
        $this->mustPass($payload);
        if ($this->pending->needed()) {
            $this->pending->ask('branding.rollback', ['version' => $version, 'live' => $this->themes->live()['version']], ['version' => (string) $version], $by);

            return ['state' => 'waiting', 'version' => $version];
        }

        return ['state' => 'published', 'version' => $this->write($payload, 'rollback', $version, $by, null)];
    }

    /**
     * What a second person agreed to. The draft has to be the one that was asked for, and the live look
     * the one it was compared with: a look that went live in between is not written over in silence.
     *
     * @param  array<string, mixed>  $payload
     * @return array{version: int}
     */
    public function applyApproved(string $action, array $payload, User $by): array
    {
        $live = $this->themes->live()['version'];
        if (($payload['live'] ?? null) !== $live) {
            throw new BrandingRefused('look_moved', ['version' => (string) $live]);
        }
        if ($action === 'branding.rollback') {
            $version = is_int($payload['version'] ?? null) ? $payload['version'] : 0;
            $look = $this->themes->version($version) ?? throw new BrandingRefused('no_version', status: 404);
            $this->mustPass($look);

            return ['version' => $this->write($look, 'rollback', $version, $by, null)];
        }
        $revision = is_int($payload['revision'] ?? null) ? $payload['revision'] : 0;
        $draftId = Scalar::text($payload['draft'] ?? '');
        $draft = $this->draftAt($draftId, $revision);
        $this->mustPass($draft);

        return ['version' => $this->write($draft, 'publish', null, $by, [$draftId, $revision])];
    }

    /**
     * Whom and what a publish reaches, counted (B7-S19 S08).
     *
     * @return array{staff: int, widgets: int, sites: list<string>, emails: int, languages: int}
     */
    public function reach(): array
    {
        /** @var list<string> $origins */
        $origins = [];
        foreach (DB::table('widgets')->whereNull('deleted_at')->pluck('allowed_origins')->all() as $raw) {
            foreach (is_string($raw) ? (array) json_decode($raw, true) : [] as $origin) {
                $host = is_string($origin) ? parse_url($origin, PHP_URL_HOST) : null;
                $origins[] = is_string($host) ? $host : (is_string($origin) ? $origin : '');
            }
        }

        return [
            'staff' => DB::table('users')->whereNotNull('role_id')->whereNull('disabled_at')->count(),
            'widgets' => DB::table('widgets')->whereNull('deleted_at')->count(), 'sites' => array_slice(array_values(array_unique(array_filter($origins))), 0, 5),
            'emails' => count(EmailTemplates::ALL) - count(EmailTemplates::NOT_SENT_YET), 'languages' => count($this->languages->forCustomers()),
        ];
    }

    /** @return Payload */
    private function draftAt(string $draftId, int $revision): array
    {
        $draft = $this->themes->draft() ?? throw new BrandingRefused('no_draft');
        if (! DB::table('theme_drafts')->whereRaw('id::text = ?', [$draftId])->where('revision', $revision)->exists()) {
            throw new BrandingRefused('draft_moved');
        }

        return $draft;
    }

    /** @param Payload $payload */
    private function mustPass(array $payload): void
    {
        try {
            $report = $this->checks->of($payload);
        } catch (Throwable $e) {
            Log::error('the checks of a look could not run: nothing is published', ['metric' => 'branding.checks_away', 'exception' => $e::class, 'error' => $e->getMessage()]);
            throw new BrandingRefused('checks_away', status: 503);
        }
        if ($report['failures'] !== []) {
            throw new BrandingRefused('checks', ['count' => (string) count($report['failures'])], 422);
        }
    }

    /**
     * @param  Payload  $payload
     * @param  array{0: string, 1: int}|null  $from  the draft and its state
     */
    private function write(array $payload, string $kind, ?int $restored, User $by, ?array $from): int
    {
        $version = DB::transaction(function () use ($payload, $kind, $restored, $by, $from): int {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 16))', ['theme:'.$this->context->tenantId()]);
            $this->themes->first();
            $this->themes->forget();
            $live = $this->themes->live();
            $version = $live['version'] + 1;
            $changes = ThemePayload::differences($payload, $live['payload']);
            if ($from !== null && DB::table('theme_drafts')->where('id', $from[0])->where('revision', $from[1])->delete() !== 1) {
                throw new BrandingRefused('draft_moved');
            }
            DB::table('theme_versions')->insert([
                'id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'version' => $version, 'kind' => $kind, 'restored_version' => $restored,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'changes' => json_encode($changes, JSON_THROW_ON_ERROR), 'published_by' => $by->identifier(),
            ]);
            // The company's name is one value with two pages that change it; the setting is where everybody reads it.
            if ($payload['company_name'] !== $this->company->now()) {
                $this->settings->set('tenant.company_name', $payload['company_name'], actorId: $by->identifier());
            }
            $this->audit->record('branding.published', 'theme', null, AuditActor::Staff, [
                'version' => $version, 'kind' => $kind, 'restored_version' => $restored, 'changes' => $changes,
                // BR-03: which state of the draft was looked at before it went out; going back shows the old look beside the live one.
                'seen' => $from === null ? 'version '.$restored : 'draft '.$from[1],
                'old_value' => array_intersect_key($live['payload'], array_flip(self::roots($changes))), 'new_value' => array_intersect_key($payload, array_flip(self::roots($changes))),
            ], actorId: $by->identifier());
            $this->events->publish('branding.published', ['tenant_id' => $this->context->tenantId(), 'version' => $version, 'kind' => $kind, 'actor_id' => $by->identifier()]);

            return $version;
        });
        $this->themes->forget();
        $this->tell();

        return $version;
    }

    /** Open chats on websites read their look again now. Staff pages ask by themselves every 45 seconds (NFR-01). */
    private function tell(): void
    {
        try {
            /** @var object{id: string, version: int|null, version_id: ?string} $widget */
            foreach (DB::table('widgets as w')->join('widget_config_versions as v', 'v.id', '=', 'w.live_version_id')->whereNull('w.deleted_at')->get(['w.id', 'v.version', 'v.id as version_id']) as $widget) {
                WidgetConfigPush::dispatch($widget->id, (int) $widget->version, (string) $widget->version_id);
            }
        } catch (Throwable $e) {
            Log::warning('open pages could not be told about the new look, they ask by themselves', ['exception' => $e::class]);
        }
    }

    /**
     * @param  list<string>  $changes
     * @return list<string>
     */
    private static function roots(array $changes): array
    {
        return array_values(array_unique(array_map(static fn (string $path): string => explode('.', $path)[0], $changes)));
    }
}
