<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Settings\SettingsCatalog;
use App\Domain\Settings\SettingsPage;
use App\Domain\Translations\LanguageRefused;
use App\Domain\Translations\Languages;
use App\Domain\Translations\OperatorTexts;
use App\Domain\Translations\Readiness;
use App\Domain\Translations\ShippedTexts;
use App\Domain\Translations\TextFile;
use App\Domain\Translations\TextManager;
use App\Domain\Translations\TextOverrides;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Settings\LocalTime;
use App\Support\Values\Scalar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Doc 16 FR-06, FR-07 (B6-S14): the languages of a company, the platform's texts it words anew, and its own texts. */
final class TextsController extends SettingsScreens
{
    public function __construct(
        private readonly Languages $languages,
        private readonly TextManager $texts,
        private readonly TextOverrides $own,
        private readonly OperatorTexts $operator,
        private readonly CapabilityMapProvider $maps,
    ) {}

    // ── N09 to N11: the languages ──────────────────────────────────────────

    public function languages(Request $request, Readiness $readiness, SettingsPage $settings, SettingsCatalog $catalog): InertiaResponse
    {
        return Inertia::render('Admin/Settings/Languages', $this->base($request, 'Admin/Settings/Languages', 'translations') + [
            'default' => $this->languages->default(),
            'row' => fn (): array => $settings->rows([$catalog->find('tenant.default_language')]),
            'rowCopy' => __('settings.screen'), 'words' => ['confirm' => __('settings.confirm')],
            'chain' => array_map($this->name(...), $this->languages->chain($this->languages->default() === 'en' ? 'am' : $this->languages->default())),
            'languages' => fn (): array => array_map(function (string $code, array $state) use ($readiness): array {
                $ready = $readiness->of($code);

                return ['code' => $code] + $this->name($code) + $state + ['readiness' => ['parts' => array_map($this->part(...), $ready['parts'])] + $ready];
            }, array_keys($this->languages->all()), array_values($this->languages->all())),
        ]);
    }

    public function change(Request $request, string $code): JsonResponse
    {
        $input = $this->read($request, ['on' => ['required', 'boolean'], 'customers' => ['required', 'boolean']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        try {
            if (! $this->languages->change($code, (bool) $input['on'], (bool) $input['customers'], $this->person($request)->identifier())) {
                $this->nothingChanged($request);
            }
        } catch (LanguageRefused $refused) {
            return $this->refused($refused->reason, (string) __('translations.languages.refusal.'.$refused->reason, ['language' => (string) __('ref.language.'.$code)]), status: $refused->reason === 'unknown' ? 404 : 409);
        }

        return new JsonResponse(['ok' => true]);
    }

    // ── N01 to N08: the texts ──────────────────────────────────────────────

    public function page(Request $request, ShippedTexts $shipped): InertiaResponse
    {
        $language = $this->language($request);
        $operator = $request->query('show') === 'own';
        $filter = $this->filter($request);

        return Inertia::render('Admin/Settings/Texts', $this->base($request, 'Admin/Settings/Texts', 'translations') + [
            'language' => ['code' => $language] + $this->name($language),
            'languages' => array_map(fn (string $code): array => ['code' => $code] + $this->name($code), $this->languages->enabled()),
            'show' => $operator ? 'own' : 'shipped',
            'filter' => $filter,
            'namespaces' => $shipped->namespaces(),
            'table' => fn (): ?array => $operator ? null : $this->texts->page($language, $filter, self::text($request->query('after'))),
            'operator' => fn (): ?array => $operator ? $this->operator->in($language, $this->maps->mapFor($this->person($request))) : null,
            'orphans' => fn (): array => array_map(fn (array $o): array => $o + ['language_name' => $this->name($o['language'])['own']], $this->own->orphans()),
        ]);
    }

    public function save(Request $request, string $language): JsonResponse
    {
        $input = $this->read($request, ['key' => ['required', 'string', 'max:200'], 'value' => ['present', 'nullable', 'string', 'max:'.(4 * 4000)], 'version' => ['sometimes', 'nullable', 'integer', 'min:0']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        $key = Scalar::text($input['key']);
        $result = $this->own->put($key, $this->known($language), Scalar::text($input['value'] ?? ''), $this->person($request)->identifier(), isset($input['version']) ? Scalar::number($input['version']) : null);
        if ($result['state'] === 'refused' && isset($result['refusal'])) {
            return $this->notTaken($result['refusal']);
        }
        if ($result['state'] === 'conflict') {
            return $this->refused('conflict', (string) __('translations.refusal.conflict', ['value' => $result['value'] ?? '']), ['row' => $this->texts->one($key, $language)]);
        }
        if ($result['state'] === 'same') {
            $this->nothingChanged($request);
        }

        return new JsonResponse(['row' => $this->texts->one($key, $language)]);
    }

    public function reset(Request $request, string $language): JsonResponse
    {
        $input = $this->read($request, ['key' => ['required', 'string', 'max:200']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        if (! $this->own->reset(Scalar::text($input['key']), $this->known($language), $this->person($request)->identifier())) {
            $this->nothingChanged($request);
        }

        return new JsonResponse(['row' => $this->texts->one(Scalar::text($input['key']), $language)]);
    }

    /** A text of the company's own. Its module's right is asked here, on top of the page's (N02). */
    public function saveOwn(Request $request, string $language): JsonResponse
    {
        $input = $this->read($request, ['id' => ['required', 'string', 'max:200'], 'value' => ['present', 'nullable', 'string', 'max:20000']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        $id = Scalar::text($input['id']);
        $right = OperatorTexts::RIGHTS[strtok($id, ':')] ?? null;
        if ($right === null || ! $this->maps->mapFor($this->person($request))->allows($right)) {
            return ProblemDetails::response(ErrorCode::Forbidden, 403, (string) __('translations.own.locked', ['right' => (string) $right]));
        }
        $result = $this->operator->put($id, $this->known($language), Scalar::text($input['value'] ?? ''), $this->person($request)->identifier());
        if ($result['state'] === 'refused' && isset($result['refusal'])) {
            return $this->notTaken($result['refusal']);
        }
        if ($result['state'] === 'same' || str_starts_with($id, 'survey:')) {
            $this->nothingChanged($request); // the survey's words are platform texts: that door wrote its own entry
        }

        return new JsonResponse(['ok' => true]);
    }

    // ── N06, N07: files, and texts without a place ─────────────────────────

    public function export(Request $request, string $language, TextFile $file, AuditLogger $audit): StreamedResponse
    {
        $language = $this->known($language);
        $rows = [...$this->texts->export($language, $this->filter($request))];
        $audit->record('translation.exported', 'translation_override', null, AuditActor::Staff, ['language' => $language, 'rows' => count($rows)], actorId: $this->person($request)->identifier());

        return new StreamedResponse(static function () use ($file, $rows, $language): void {
            $out = fopen('php://output', 'w');
            if ($out !== false) {
                $file->write($rows, $language, $out);
                fclose($out);
            }
        }, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => sprintf('attachment; filename="texts-%s-%s.csv"', $language, app(LocalTime::class)->day()),
            'Cache-Control' => 'no-store',
        ]);
    }

    /** `apply` false reads the file and says what would happen; true does it, after reading it again. Nothing is kept in between. */
    public function import(Request $request, string $language, TextFile $file, AuditLogger $audit): JsonResponse
    {
        $input = $this->read($request, ['file' => ['required', 'file', 'max:'.intdiv(TextFile::MOST_BYTES, 1024)], 'apply' => ['sometimes', 'boolean']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        $language = $this->known($language);
        /** @var UploadedFile $upload */
        $upload = $input['file'];
        try {
            $read = $file->read((string) $upload->getRealPath(), $language);
        } catch (RuntimeException $e) {
            $this->nothingChanged($request);

            return $this->refused($e->getMessage(), (string) __('translations.file.refusal.'.$e->getMessage(), ['language' => $this->name($language)['own'], 'code' => $language, 'limit' => number_format(TextFile::MOST_ROWS)]), status: 422);
        }
        if (! filter_var($input['apply'] ?? false, FILTER_VALIDATE_BOOL)) {
            $this->nothingChanged($request);

            // Every refused line with its reason; of the others only the first ones, they are counted.
            $lines = [...array_filter($read['lines'], static fn (array $l): bool => $l['verdict'] === 'refused'), ...array_slice(array_filter($read['lines'], static fn (array $l): bool => $l['verdict'] !== 'refused'), 0, 200)];
            usort($lines, static fn (array $a, array $b): int => $a['row'] <=> $b['row']);

            return new JsonResponse(['counts' => $read['counts'], 'lines' => $lines, 'name' => mb_substr($upload->getClientOriginalName(), 0, 120)]);
        }
        $applied = $this->own->putMany($read['texts'], $language, $this->person($request)->identifier());
        $audit->record('translation.imported', 'translation_override', null, AuditActor::Staff, [
            'language' => $language, 'rows' => $read['counts']['rows'], 'applied' => $applied, 'refused' => $read['counts']['refused'],
        ], actorId: $this->person($request)->identifier());

        return new JsonResponse(['applied' => $applied]);
    }

    public function removeOrphans(Request $request): JsonResponse
    {
        $count = $this->own->removeOrphans($this->person($request)->identifier());
        if ($count === 0) {
            $this->nothingChanged($request);
        }

        return new JsonResponse(['removed' => $count]);
    }

    /** @param array{0: string, 1: array<string, string>} $refusal */
    private function notTaken(array $refusal): JsonResponse
    {
        return $this->refused($refusal[0], (string) __('translations.refusal.'.$refusal[0], $refusal[1]), status: 422);
    }

    private function language(Request $request): string
    {
        $asked = $request->query('language');
        $enabled = $this->languages->enabled();
        if (is_string($asked) && in_array($asked, $enabled, true)) {
            return $asked;
        }
        $others = array_values(array_diff($enabled, ['en']));
        $default = $this->languages->default();

        return in_array($default, $others, true) ? $default : ($others[0] ?? 'en');
    }

    private function known(string $language): string
    {
        abort_unless(isset($this->languages->all()[$language]), 404);

        return $language;
    }

    /** @return array{state: 'missing'|'modified'|'all', namespace: ?string, class: ?string, q: ?string} */
    private function filter(Request $request): array
    {
        $state = $request->query('state');
        $class = $request->query('class');
        $namespace = self::text($request->query('namespace'));

        return [
            'state' => $state === 'modified' || $state === 'all' ? $state : 'missing',
            'namespace' => $namespace !== null && preg_match('/^[a-z_]{1,40}$/', $namespace) === 1 ? $namespace : null,
            'class' => $class === 'customer' || $class === 'team' ? $class : null,
            'q' => mb_substr((string) self::text($request->query('q')), 0, 100) ?: null,
        ];
    }

    /** @return array{own: string, name: string} */
    private function name(string $code): array
    {
        return ['own' => (string) __('ref.language_own.'.$code), 'name' => (string) __('ref.language.'.$code)];
    }

    /**
     * @param  array{part: string, done: int, of: int}  $part
     * @return array{part: string, done: int, of: int, label: string}
     */
    private function part(array $part): array
    {
        return $part + ['label' => (string) __('translations.languages.part.'.$part['part'])];
    }
}
