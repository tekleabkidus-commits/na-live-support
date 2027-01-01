<?php

declare(strict_types=1);

namespace App\Domain\Translations;

use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Cache\HeldCopy;
use App\Support\Events\EventPublisher;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Which languages a company works in (Doc 16 FR-07, B6-S14 N09 to N11). Two questions per
 * language: may the team choose it, and is it offered to customers.
 *
 * English is always on and always last in the chain, and the company's own default language
 * cannot be switched off while it is the default. Offering a language to customers needs the
 * company's own texts in it (Readiness); how much of the platform's texts is translated only
 * informs, because those fall back to English.
 */
final class Languages
{
    /** What a company that never opened the page works with (Doc 01 C-08's launch pair). */
    private const AT_FIRST = ['en', 'am'];

    private const SHARED_SECONDS = 3600;

    public function __construct(
        private readonly HeldCopy $held,
        private readonly TenantContext $context,
        private readonly SettingsRepository $settings,
        private readonly AuditLogger $audit,
        private readonly EventPublisher $events,
        private readonly Readiness $readiness,
    ) {}

    /** @return array<string, array{on: bool, customers: bool, direction: string}> every language of the reference list, English first */
    public function all(): array
    {
        /** @var array<string, array{on: bool, customers: bool, direction: string}> */
        return $this->held->read('languages', self::SHARED_SECONDS, static function (): array {
            $own = DB::table('tenant_languages')->get(['language_code', 'is_enabled', 'is_customer_enabled'])->keyBy('language_code');
            $all = [];
            /** @var object{code: string, direction: string} $row */
            foreach (DB::table('ref_languages')->whereNull('deprecated_at')->orderByRaw("code <> 'en', code <> 'am', code")->get(['code', 'direction']) as $row) {
                $set = $own->get($row->code);
                $first = in_array($row->code, self::AT_FIRST, true);
                $all[$row->code] = [
                    'on' => is_object($set) ? (bool) $set->is_enabled : $first,
                    'customers' => is_object($set) ? (bool) $set->is_customer_enabled : $first,
                    'direction' => $row->direction,
                ];
            }

            return $all;
        }) ?: ['en' => ['on' => true, 'customers' => true, 'direction' => 'ltr']];
    }

    /** @return list<string> */
    public function enabled(): array
    {
        return array_keys(array_filter($this->all(), static fn (array $l): bool => $l['on']));
    }

    /** @return list<string> */
    public function forCustomers(): array
    {
        return array_keys(array_filter($this->all(), static fn (array $l): bool => $l['customers']));
    }

    /**
     * The same question for every one of these languages.
     *
     * @template T
     *
     * @param  list<string>  $languages
     * @param  callable(string): T  $ask
     * @return array<string, T>
     */
    public static function each(array $languages, callable $ask): array
    {
        $answers = [];
        foreach ($languages as $language) {
            $answers[$language] = $ask($language);
        }

        return $answers;
    }

    public function default(): string
    {
        $language = $this->settings->get('tenant.default_language');

        return is_string($language) && $language !== '' ? $language : 'en';
    }

    /**
     * @return bool false: it was like that already
     *
     * @throws LanguageRefused
     */
    public function change(string $code, bool $on, bool $customers, string $actorId): bool
    {
        $all = $this->all();
        if (! isset($all[$code])) {
            throw new LanguageRefused('unknown');
        }
        $customers = $customers && $on;
        if ($code === 'en' && (! $on || ! $customers)) {
            throw new LanguageRefused('english');
        }
        if ($code === $this->default() && (! $on || ! $customers)) {
            throw new LanguageRefused('default');
        }
        if ($customers && ! $all[$code]['customers'] && ! $this->readiness->of($code)['ready']) {
            throw new LanguageRefused('not_ready');
        }
        if ($all[$code]['on'] === $on && $all[$code]['customers'] === $customers) {
            return false;
        }

        DB::transaction(function () use ($code, $on, $customers, $actorId, $all): void {
            DB::table('tenant_languages')->upsert(
                [['id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'language_code' => $code, 'is_enabled' => $on, 'is_customer_enabled' => $customers, 'changed_by' => $actorId]],
                ['tenant_id', 'language_code'],
                ['is_enabled', 'is_customer_enabled', 'changed_by', 'changed_at' => DB::raw('clock_timestamp()')],
            );
            $said = static fn (bool $on, bool $customers): string => $customers ? 'customers' : ($on ? 'team' : 'off');
            $this->audit->record('languages.changed', 'tenant_language', null, AuditActor::Staff, [
                'language' => $code, 'old_value' => $said($all[$code]['on'], $all[$code]['customers']), 'new_value' => $said($on, $customers),
            ], actorId: $actorId);
            $this->events->publish('languages.changed', [
                'tenant_id' => $this->context->tenantId(), 'language_code' => $code, 'is_enabled' => $on, 'is_customer_enabled' => $customers,
            ]);
        });
        $this->held->forget('languages');

        return true;
    }

    /** @return list<string> the order in which a text is looked for (N11) */
    public function chain(string $chosen): array
    {
        return array_values(array_unique([$chosen, $this->default(), 'en']));
    }
}
