<?php

declare(strict_types=1);

namespace App\Domain\Translations;

use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Cache\HeldCopy;
use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A company's own wording (Doc 16 FR-06, T-03): one row per key and language, shown instead of
 * the shipped text from the next render on (NFR-04). The shipped text is never touched, so the
 * way back is deleting the row, and the page always has the original to show beside it.
 */
final class TextOverrides
{
    private const SHARED_SECONDS = 86400;

    public function __construct(
        private readonly HeldCopy $held,
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly EventPublisher $events,
        private readonly ShippedTexts $shipped,
        private readonly TextRules $rules,
    ) {}

    /**
     * What the translator puts over the shipped texts. A row whose key a release took away is not
     * in here: it is kept, listed and never shown (EC-03).
     *
     * @return array<string, string>
     */
    public function in(string $language): array
    {
        /** @var array<string, string> */
        return $this->held->read('texts:'.$language, self::SHARED_SECONDS, fn (): array => array_intersect_key(
            DB::table('translation_overrides')->where('language_code', $language)->pluck('value', 'key')->all(),
            $this->shipped->in('en'),
        ));
    }

    /**
     * @return array{state: 'saved'|'same'|'refused'|'conflict', refusal?: array{0: string, 1: array<string, string>}, value?: string}
     */
    public function put(string $key, string $language, string $value, string $actorId, ?int $version = null): array
    {
        $value = str_replace("\r\n", "\n", trim($value));
        $shipped = $this->shipped->in('en')[$key] ?? null;
        if ($shipped === null) {
            return ['state' => 'refused', 'refusal' => ['unknown_key', []]];
        }
        $refusal = $this->rules->refusal($key, $shipped, $value);
        if ($refusal !== null) {
            return ['state' => 'refused', 'refusal' => $refusal];
        }

        $result = DB::transaction(function () use ($key, $language, $value, $actorId, $version): array {
            $result = $this->write($key, $language, $value, $actorId, $version);
            if ($result['state'] === 'saved') {
                $this->announce($language, 1);
            }

            return $result;
        });
        $this->held->forget('texts:'.$language);

        return $result;
    }

    /**
     * A checked file (T-03): every line with its own audit entry, one event for all of them.
     *
     * @param  array<string, string>  $texts
     */
    public function putMany(array $texts, string $language, string $actorId): int
    {
        $saved = DB::transaction(function () use ($texts, $language, $actorId): int {
            $saved = 0;
            foreach ($texts as $key => $value) {
                $saved += $this->write($key, $language, $value, $actorId, null)['state'] === 'saved' ? 1 : 0;
            }
            if ($saved > 0) {
                $this->announce($language, $saved);
            }

            return $saved;
        });
        $this->held->forget('texts:'.$language);

        return $saved;
    }

    /** @return array{state: 'saved'|'same'|'conflict', value?: string} */
    private function write(string $key, string $language, string $value, string $actorId, ?int $version): array
    {
        /** @var object{value: string, version: int|string}|null $row */
        $row = DB::table('translation_overrides')->where('key', $key)->where('language_code', $language)->lockForUpdate()->first(['value', 'version']);
        $old = $row->value ?? $this->shipped->in($language)[$key] ?? null;
        if ($old === $value) {
            return ['state' => 'same'];
        }
        if ($version !== null && (int) ($row->version ?? 0) !== $version) {
            return ['state' => 'conflict', 'value' => (string) $old];
        }
        if (($this->shipped->in($language)[$key] ?? null) === $value) {
            DB::table('translation_overrides')->where('key', $key)->where('language_code', $language)->delete(); // written back to the shipped words: no change is left
        } else {
            DB::table('translation_overrides')->upsert(
                [['id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'key' => $key, 'language_code' => $language, 'value' => $value, 'updated_by' => $actorId]],
                ['tenant_id', 'language_code', 'key'],
                ['value', 'updated_by', 'updated_at' => DB::raw('clock_timestamp()'), 'version' => DB::raw('translation_overrides.version + 1')],
            );
        }
        $this->tell($key, $language, $old, $value, $actorId);

        return ['state' => 'saved'];
    }

    /** Back to the shipped text. False: there was nothing to put back. */
    public function reset(string $key, string $language, string $actorId): bool
    {
        $done = DB::transaction(function () use ($key, $language, $actorId): bool {
            $old = DB::table('translation_overrides')->where('key', $key)->where('language_code', $language)->lockForUpdate()->value('value');
            if (! is_string($old)) {
                return false;
            }
            DB::table('translation_overrides')->where('key', $key)->where('language_code', $language)->delete();
            $this->tell($key, $language, $old, null, $actorId);
            $this->announce($language, 1);

            return true;
        });
        $this->held->forget('texts:'.$language);

        return $done;
    }

    /** @return list<array{key: string, language: string, value: string}> changes whose text a release took away (EC-03) */
    public function orphans(): array
    {
        $known = $this->shipped->in('en');
        $orphans = [];
        /** @var object{key: string, language_code: string, value: string} $row */
        foreach (DB::table('translation_overrides')->orderBy('key')->get(['key', 'language_code', 'value']) as $row) {
            if (! isset($known[$row->key])) {
                $orphans[] = ['key' => $row->key, 'language' => $row->language_code, 'value' => $row->value];
            }
        }

        return $orphans;
    }

    /** One press of a person, and never by itself (EC-03). */
    public function removeOrphans(string $actorId): int
    {
        return DB::transaction(function () use ($actorId): int {
            $orphans = $this->orphans();
            if ($orphans === []) {
                return 0;
            }
            foreach ($orphans as $orphan) {
                DB::table('translation_overrides')->where('key', $orphan['key'])->where('language_code', $orphan['language'])->delete();
            }
            $this->audit->record('translation.orphans_removed', 'translation_override', null, AuditActor::Staff, [
                'count' => count($orphans), 'keys' => $orphans, // with their words: this was the only copy
            ], actorId: $actorId);

            return count($orphans);
        });
    }

    private function tell(string $key, string $language, ?string $old, ?string $new, string $actorId): void
    {
        $this->audit->record('translation.override_changed', 'translation_override', null, AuditActor::Staff, [
            'key' => $key, 'language' => $language, 'old_value' => $old, 'new_value' => $new,
        ], actorId: $actorId);
    }

    private function announce(string $language, int $count): void
    {
        $this->events->publish('translations.changed', ['tenant_id' => $this->context->tenantId(), 'language_code' => $language, 'keys_changed' => $count]);
    }
}
