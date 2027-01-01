<?php

declare(strict_types=1);

namespace App\Domain\Translations;

use App\Domain\Ai\Config\ConfigVersions;
use App\Domain\Modules\ModuleGate;
use App\Domain\Telegram\Direct\TemplateResolver;
use App\Domain\Webchat\Config\WidgetConfigReader;
use App\Domain\Webchat\Designer\ConfigRefused;
use App\Domain\Webchat\Designer\WidgetConfigPublisher;
use App\Models\Widget;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Rbac\CapabilityMap;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The texts a company wrote itself, in one list (Doc 16 FR-06b, B6-S14 N02): bot messages, the
 * widget's welcome, the survey, the responsible-gaming message. Each stays in the store of the
 * module that sends it, is saved through that module's own door and needs that module's own
 * right. SMS templates are only counted here: segments and opt-out words live in their editor.
 *
 * @phpstan-type Text array{id: string, kind: string, name: string, where: string, text: ?string, shipped: ?string, before: ?string, changed: bool, right: string, locked: bool, href: ?string, plain_link: bool}
 */
final class OperatorTexts
{
    public const RIGHTS = [
        'bot' => 'telegram.bots.manage',
        'welcome' => 'webchat.widgets.configure',
        'survey' => 'languages.manage',
        'rg' => 'ai.guardrails.edit',
        'sms' => 'sms.templates.view',
    ];

    /** Field of the guardrails => the shipped text that it stands over (Doc 09 FR-13, FR-19a). */
    public const REGULATED = ['rg_template' => 'ai.rg.template', 'disclosure' => 'ai.disclosure.sentence'];

    private const LONGEST = ['bot' => 4096, 'welcome' => 300, 'rg_template' => 2000, 'disclosure' => 300];

    public function __construct(
        private readonly ModuleGate $modules,
        private readonly ConfigVersions $ai,
        private readonly WidgetConfigReader $widgets,
        private readonly WidgetConfigPublisher $publisher,
        private readonly TextOverrides $own,
        private readonly ShippedTexts $shipped,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    /** @return list<Text> */
    public function in(string $language, CapabilityMap $rights): array
    {
        $rows = [];
        $before = $this->before($language);
        $add = static function (string $id, string $kind, string $name, string $where, ?string $text, ?string $shipped, bool $changed, ?string $href = null) use (&$rows, $rights, $before): void {
            $right = self::RIGHTS[$kind];
            $rows[] = [
                'id' => $id, 'kind' => $kind, 'name' => $name, 'where' => $where, 'text' => $text, 'shipped' => $shipped,
                'before' => $shipped ?? $before[$id] ?? null, 'changed' => $changed,
                'right' => $right, 'locked' => ! $rights->allows($right), 'href' => $href, 'plain_link' => $kind === 'sms',
            ];
        };

        if ($this->modules->on('telegram.enabled')) {
            $bodies = [];
            /** @var object{bot_id: string, template_key: string, body: string, updated_by: ?string} $t */
            foreach (DB::table('telegram_templates')->where('language', $language)->get(['bot_id', 'template_key', 'body', 'updated_by']) as $t) {
                $bodies[$t->bot_id.'/'.$t->template_key] = $t;
            }
            /** @var object{id: string, username: string} $bot */
            foreach (DB::table('telegram_bots')->where('status', 'active')->orderBy('created_at')->get(['id', 'username']) as $bot) {
                foreach (TemplateResolver::REQUIRED_KEYS as $key) {
                    $row = $bodies[$bot->id.'/'.$key] ?? null;
                    $add('bot:'.$bot->id.':'.$key, 'bot', (string) __('telegram.ui.templates.job_'.$key), '@'.$bot->username, $row?->body, null, $row !== null && $row->updated_by !== null);
                }
            }
        }
        if ($this->modules->on('livechat.enabled')) {
            $greeting = $this->own->in($language)['widget.home.greeting'] ?? $this->shipped->in($language)['widget.home.greeting'] ?? null;
            foreach (Widget::query()->whereNull('deleted_at')->orderBy('created_at')->limit(50)->get() as $widget) {
                $welcome = data_get($this->widgets->live($widget)['config'], 'content.welcome', []);
                $text = is_array($welcome) && is_string($welcome[$language] ?? null) && trim($welcome[$language]) !== '' ? $welcome[$language] : null;
                $anyOwn = is_array($welcome) && array_filter($welcome, static fn (mixed $w): bool => is_string($w) && trim($w) !== '') !== [];
                $add('welcome:'.Scalar::text($widget->getKey()), 'welcome', (string) __('translations.own.welcome'), Scalar::text($widget->getAttribute('name')), $text ?? ($anyOwn ? null : $greeting), $greeting, $text !== null);
            }
        }
        if ($this->modules->on('surveys.enabled')) {
            foreach (Readiness::SURVEY as $key) {
                $own = $this->own->in($language)[$key] ?? null;
                $shipped = $this->shipped->in($language)[$key] ?? null;
                $add('survey:'.$key, 'survey', (string) __('translations.own.'.str_replace('.', '_', $key)), (string) __('translations.own.where_'.(str_starts_with($key, 'widget.') ? 'widget' : 'telegram')), $own ?? $shipped, $shipped, $own !== null);
            }
        }
        $guardrails = $this->guardrails();
        foreach (self::REGULATED as $field => $key) {
            $own = data_get($guardrails, $field.'.'.$language);
            $own = is_string($own) && trim($own) !== '' ? $own : null;
            $shipped = $this->shipped->in($language)[$key] ?? null;
            $add('rg:'.$field, 'rg', (string) __('translations.own.'.$field), (string) __('translations.own.where_rg'), $own ?? $shipped, $shipped, $own !== null);
        }

        if ($this->modules->on('sms.enabled')) {
            $count = DB::table('sms_templates')->whereNull('deleted_at')->where('language', $language)->count();
            $add('sms', 'sms', (string) __('translations.own.sms'), 'SMS', trans_choice('translations.own.sms_count', $count), null, false, '/admin/sms/templates');
        }

        return $rows;
    }

    /**
     * Saves one text through its owner. The caller checked the right that RIGHTS names.
     *
     * @return array{state: 'saved'|'same'|'refused', refusal?: array{0: string, 1: array<string, string>}}
     */
    public function put(string $id, string $language, string $value, string $actorId): array
    {
        [$kind, $which, $key] = [...explode(':', $id, 3), '', ''];
        $value = str_replace("\r\n", "\n", trim($value));
        if ($kind === 'survey') {
            $result = $this->own->put($which, $language, $value, $actorId);

            return ['state' => $result['state'] === 'conflict' ? 'same' : $result['state']] + (isset($result['refusal']) ? ['refusal' => $result['refusal']] : []);
        }
        $refusal = $this->refusal($kind === 'rg' ? $which : $kind, $value);
        if ($refusal !== null) {
            return ['state' => 'refused', 'refusal' => $refusal];
        }

        return match ($kind) {
            'bot' => $this->bot($which, $key, $language, $value, $actorId),
            'welcome' => $this->welcome($which, $language, $value, $actorId),
            'rg' => $this->regulated($which, $language, $value, $actorId),
            default => ['state' => 'refused', 'refusal' => ['unknown_key', []]],
        };
    }

    /**
     * What stood there before the last change, from the audit trail: where nothing was shipped,
     * that is the way back (N02: nothing you change is ever the only copy).
     *
     * @return array<string, string> id => text
     */
    private function before(string $language): array
    {
        $before = [];
        foreach (DB::table('audit_log')->where('action_key', 'translation.own_text_changed')->where('payload->language', $language)->orderByDesc('created_at')->limit(200)->pluck('payload')->all() as $payload) {
            $entry = json_decode(Scalar::text($payload), true);
            if (is_array($entry) && is_string($entry['kind'] ?? null) && is_string($entry['which'] ?? null)) {
                $before[$entry['kind'].':'.$entry['which']] ??= is_string($entry['old_value'] ?? null) ? $entry['old_value'] : '';
            }
        }

        return array_filter($before, static fn (string $text): bool => $text !== '');
    }

    /** @return array{0: string, 1: array<string, string>}|null */
    private function refusal(string $kind, string $value): ?array
    {
        if ($value === '') {
            return ['empty', []];
        }
        $limit = self::LONGEST[$kind] ?? 300;
        if (mb_strlen($value) > $limit) {
            return ['too_long', ['limit' => number_format($limit)]];
        }
        if (preg_match('#</?[a-zA-Z][^>]*>#', $value) === 1) {
            return ['markup', []];
        }
        $known = $kind === 'bot' ? ['{{first_name}}', '{{queue_wait}}'] : [];
        $new = array_diff(array_map(static fn (string $p): string => preg_replace('/\s+/', '', $p) ?? $p, self::variables($value)), $known);

        return $new === [] ? null : ['placeholder_new', ['name' => implode(', ', $new)]];
    }

    /** @return list<string> */
    private static function variables(string $text): array
    {
        preg_match_all('/\{\{[^}]*\}\}/', $text, $found);

        return array_values(array_unique($found[0]));
    }

    /** @return array{state: 'saved'|'same'|'refused', refusal?: array{0: string, 1: array<string, string>}} */
    private function bot(string $botId, string $key, string $language, string $value, string $actorId): array
    {
        if (! Str::isUuid($botId) || ! in_array($key, TemplateResolver::REQUIRED_KEYS, true) || ! DB::table('telegram_bots')->where('id', $botId)->exists()) {
            return ['state' => 'refused', 'refusal' => ['unknown_key', []]];
        }

        return DB::transaction(function () use ($botId, $key, $language, $value, $actorId): array {
            $at = ['bot_id' => $botId, 'language' => $language, 'template_key' => $key];
            $old = DB::table('telegram_templates')->where($at)->lockForUpdate()->value('body');
            if ($old === $value) {
                return ['state' => 'same'];
            }
            DB::table('telegram_templates')->upsert(
                [$at + ['id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'body' => $value, 'updated_by' => $actorId, 'created_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()')]],
                ['tenant_id', 'bot_id', 'language', 'template_key'],
                ['body', 'updated_by', 'updated_at'],
            );
            $this->tell('bot', $botId.':'.$key, $language, is_string($old) ? $old : null, $value, $actorId);

            return ['state' => 'saved'];
        });
    }

    /** @return array{state: 'saved'|'same'|'refused', refusal?: array{0: string, 1: array<string, string>}} */
    private function welcome(string $widgetId, string $language, string $value, string $actorId): array
    {
        $widget = Str::isUuid($widgetId) ? Widget::query()->whereNull('deleted_at')->find($widgetId) : null;
        if ($widget === null) {
            return ['state' => 'refused', 'refusal' => ['unknown_key', []]];
        }
        $config = $this->widgets->live($widget)['config'];
        $old = data_get($config, 'content.welcome.'.$language);
        if ($old === $value) {
            return ['state' => 'same'];
        }
        $content = is_array($config['content'] ?? null) ? $config['content'] : [];
        $content['welcome'] = [$language => $value] + (is_array($content['welcome'] ?? null) ? $content['welcome'] : []);
        $config['content'] = $content;
        try {
            $this->publisher->publish($widget, $config, $actorId, (string) __('translations.own.welcome_note', ['language' => (string) __('ref.language.'.$language)]));
        } catch (ConfigRefused) {
            return ['state' => 'refused', 'refusal' => ['owner', []]]; // the live configuration does not pass the designer's rules any more: it is repaired there
        }
        $this->tell('welcome', $widgetId, $language, is_string($old) ? $old : null, $value, $actorId);

        return ['state' => 'saved'];
    }

    /** @return array{state: 'saved'|'same'|'refused', refusal?: array{0: string, 1: array<string, string>}} */
    private function regulated(string $field, string $language, string $value, string $actorId): array
    {
        if (! isset(self::REGULATED[$field])) {
            return ['state' => 'refused', 'refusal' => ['unknown_key', []]];
        }
        $payload = $this->guardrails();
        $texts = is_array($payload[$field] ?? null) ? $payload[$field] : [];
        $old = is_string($texts[$language] ?? null) ? $texts[$language] : ($this->shipped->in($language)[self::REGULATED[$field]] ?? null);
        if ($old === $value) {
            return ['state' => 'same'];
        }
        $payload[$field] = [$language => $value] + $texts;
        DB::transaction(function () use ($payload, $actorId, $field, $language, $old, $value): void {
            $this->ai->publish($this->ai->draft('guardrails', 'default', $payload, $actorId), $actorId);
            $this->tell('rg', $field, $language, $old, $value, $actorId);
        });

        return ['state' => 'saved'];
    }

    /** @return array<string, mixed> */
    private function guardrails(): array
    {
        $row = $this->ai->published('guardrails', 'default');
        /** @var array<string, mixed>|null $payload */
        $payload = $row === null ? null : json_decode($row->payload, true);

        return is_array($payload) ? $payload : [];
    }

    private function tell(string $kind, string $which, string $language, ?string $old, string $new, string $actorId): void
    {
        $this->audit->record('translation.own_text_changed', 'operator_text', null, AuditActor::Staff, [
            'kind' => $kind, 'which' => $which, 'language' => $language, 'old_value' => $old, 'new_value' => $new,
        ], actorId: $actorId);
    }
}
