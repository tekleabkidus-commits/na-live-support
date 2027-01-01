<?php

declare(strict_types=1);

namespace App\Domain\Forms\Runtime;

use App\Domain\Forms\ConditionEval;
use App\Domain\Forms\VersionReader;
use App\Support\Cache\TenantCache;
use App\Support\Tenancy\TenantContext;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Doc 12 FR-21 / T-07 / EC-06 / SS-03 / FS-04 — the Telegram conversational
 * renderer of the ONE versioned contract (closes Doc 10 FR-19's tap-engine
 * half: a `form` flow target mounts here). One field per message; choice
 * fields render inline buttons (direct mode) or numbered text (business
 * mode); validation errors are friendly retries with 3-attempts-then-offer-
 * human; file fields accept native photo/document refs; `/human` at any point
 * hands off with partial data flagged incomplete (SS-03).
 *
 * State: Redis working copy (TenantCache, 24 h TTL — never the truth) + the
 * form_flow_checkpoints row UPDATED AT STEP BOUNDARIES (RIDER 3). A dead
 * Redis resumes from the row with a recap prompt (FS-04). The version is
 * pinned at start and immutable by grant — a mid-form publish never moves a
 * running flow (EC-06).
 *
 * The engine EMITS data (prompts, products); it never sends, never creates
 * tickets — completion and handoff products go through their owning doors
 * (SubmissionWriter, Doc 09's handoff packet) by the caller.
 */
final class TelegramFlowEngine
{
    private const TTL_SECONDS = 24 * 3600;

    private const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantCache $cache,
        private readonly VersionReader $versions,
    ) {}

    /** @return array<string, mixed> the first prompt */
    public function start(string $conversationId, string $formId, string $mode, ?string $customerLanguage): array
    {
        $versionId = DB::table('forms')->where('id', $formId)->where('active', true)->value('current_version_id');
        if (! is_string($versionId)) {
            throw new DomainException('form_not_published');
        }
        $contract = $this->versions->widgetContract($versionId);
        $language = WidgetContract::resolveLanguage($contract['schema'], $customerLanguage);

        $checkpointId = (string) Str::uuid7();
        DB::transaction(function () use ($checkpointId, $conversationId, $formId, $versionId, $language, $mode): void {
            // A second start supersedes the first honestly — by outcome, never delete.
            DB::table('form_flow_checkpoints')->where('conversation_id', $conversationId)->whereNull('outcome')
                ->update(['outcome' => 'superseded', 'finished_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()')]);
            DB::table('form_flow_checkpoints')->insert([
                'id' => $checkpointId, 'tenant_id' => $this->context->tenantId(),
                'conversation_id' => $conversationId, 'form_id' => $formId, 'version_id' => $versionId,
                'step_index' => 0, 'answers' => '{}', 'language' => $language, 'mode' => $mode,
            ]);
        });
        $state = [
            'checkpoint_id' => $checkpointId, 'form_id' => $formId, 'version_id' => $versionId,
            'mode' => $mode, 'language' => $language, 'answers' => [], 'attempts' => [],
        ];
        $this->putState($conversationId, $state);

        return $this->promptFor($state, $this->nextField($contract['schema'], []));
    }

    /**
     * The field the running flow waits for. `alive` is false when the working copy is gone (FS-04):
     * then only handle() can say, and it asks again from the checkpoint. `last` names the input that
     * handle() took last: its job may run again, and gets the same question again (C-09).
     *
     * @return array{alive: bool, field: string|null, last: string|null}
     */
    public function waitsFor(string $conversationId): array
    {
        $state = $this->cache->get('flow:'.$conversationId);
        if (! is_array($state)) {
            return ['alive' => false, 'field' => null, 'last' => null];
        }
        /** @var array{version_id: string, answers: array<string, mixed>, last?: array{id: string, result: array<string, mixed>}} $state */
        $slot = $this->nextField($this->versions->widgetContract($state['version_id'])['schema'], $state['answers']);

        return ['alive' => true, 'field' => $slot === null ? null : ConditionEval::keyOf($slot[1]), 'last' => $state['last']['id'] ?? null];
    }

    /** The customer went on to something else: the flow ends by outcome, never by delete. */
    public function abandon(string $conversationId): void
    {
        $state = $this->openState($conversationId);
        if ($state !== null) {
            $this->close($conversationId, $state['checkpoint_id'], 'abandoned', $state['answers']);
        }
    }

    /** SS-03 from outside the flow (a menu button "talk to a person"): the id of the flow that was handed off. */
    public function handOffOpen(string $conversationId): ?string
    {
        $state = $this->openState($conversationId);
        if ($state === null) {
            return null;
        }
        $this->handOff($conversationId, $state);

        return $state['checkpoint_id'];
    }

    /** @return array{checkpoint_id: string, form_id: string, version_id: string, mode: string, language: string, answers: array<string, mixed>, attempts: array<string, int>}|null */
    private function openState(string $conversationId): ?array
    {
        $rebuilt = $this->rebuildFromCheckpoint($conversationId); // the row says whether a flow is open at all
        $state = $rebuilt === null ? null : $this->cache->get('flow:'.$conversationId);
        if (! is_array($state) || ($state['checkpoint_id'] ?? null) !== $rebuilt['checkpoint_id']) {
            return $rebuilt;
        }

        /** @var array{checkpoint_id: string, form_id: string, version_id: string, mode: string, language: string, answers: array<string, mixed>, attempts: array<string, int>} $state */
        return $state;
    }

    /**
     * @param  array{text?: string, choice?: string, file?: string}  $input
     * @param  string|null  $inputId  names the message or press: the same one again gives the same
     *                                question again and is not taken as the next answer (C-09)
     * @return array<string, mixed> prompt | retry | offer_human | handed_off | completed | resumed
     */
    public function handle(string $conversationId, array $input, ?string $inputId = null): array
    {
        $state = $this->cache->get('flow:'.$conversationId);
        if (! is_array($state)) {
            // FS-04: Redis died — resume from the LAST DB CHECKPOINT with a recap.
            $state = $this->rebuildFromCheckpoint($conversationId);
            if ($state === null) {
                return ['kind' => 'no_flow'];
            }
            $this->putState($conversationId, $state);
            $schema = $this->versions->widgetContract($state['version_id'])['schema'];

            return ['kind' => 'resumed', 'recap_key' => 'workflow.flow.resumed_recap',
                'kept' => count($state['answers']),
            ] + $this->promptFor($state, $this->nextField($schema, $state['answers']));
        }
        /** @var array{checkpoint_id: string, form_id: string, version_id: string, mode: string, language: string, answers: array<string, mixed>, attempts: array<string, int>, last?: array{id: string, result: array<string, mixed>}} $state */
        if ($inputId !== null && isset($state['last']) && $state['last']['id'] === $inputId) {
            return $state['last']['result'];
        }
        $schema = $this->versions->widgetContract($state['version_id'])['schema'];

        if (($input['text'] ?? null) === '/human') {
            return $this->handOff($conversationId, $state);
        }

        $slot = $this->nextField($schema, $state['answers']);
        if ($slot === null) {
            return $this->finish($conversationId, $state, $schema);
        }
        [$stepIndex, $field] = $slot;
        $key = ConditionEval::keyOf($field) ?? '';
        $value = $this->extract($field, $input, $state['mode']);
        if ($value === null) {
            $state['attempts'][$key] = ($state['attempts'][$key] ?? 0) + 1;
            // FR-21: three friendly retries, then offer a human.
            $result = ($state['attempts'][$key] >= self::MAX_ATTEMPTS
                ? ['kind' => 'offer_human', 'text_key' => 'workflow.flow.offer_human']
                : ['kind' => 'retry', 'text_key' => 'workflow.flow.retry']) + $this->promptFor($state, $slot);
            $this->remember($conversationId, $state, $inputId, $result);

            return $result;
        }

        // A tick is yes or no, the same as the widget sends it.
        $state['answers'][$key] = ($field['type'] ?? null) === 'checkbox' && $value !== '' ? $value === 'true' : $value;
        unset($state['attempts'][$key]);
        $next = $this->nextField($schema, $state['answers']);
        if ($next === null || $next[0] > $stepIndex) {
            // T-07: DB checkpoint at STEP BOUNDARIES only.
            DB::table('form_flow_checkpoints')->where('id', $state['checkpoint_id'])->update([
                'step_index' => $next[0] ?? $stepIndex + 1,
                'answers' => json_encode($state['answers'], JSON_THROW_ON_ERROR),
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
        }
        if ($next === null) {
            return $this->finish($conversationId, $state, $schema);
        }
        $result = $this->promptFor($state, $next);
        $this->remember($conversationId, $state, $inputId, $result);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $result
     */
    private function remember(string $conversationId, array $state, ?string $inputId, array $result): void
    {
        $this->putState($conversationId, ($inputId === null ? [] : ['last' => ['id' => $inputId, 'result' => $result]]) + $state);
    }

    /** SS-03: `/human` (or an accepted offer) — partial data, flagged incomplete, for the packet.
     * @param  array{checkpoint_id: string, form_id: string, version_id: string, language: string, answers: array<string, mixed>, ...}  $state
     * @return array<string, mixed> */
    public function handOff(string $conversationId, array $state): array
    {
        $this->close($conversationId, $state['checkpoint_id'], 'handed_off', $state['answers']);

        return ['kind' => 'handed_off', 'form_data' => [
            'form_id' => $state['form_id'], 'version_id' => $state['version_id'],
            'answers' => $state['answers'], 'complete' => false,
        ]];
    }

    /** @param array{checkpoint_id: string, form_id: string, version_id: string, answers: array<string, mixed>} $state
     * @param array<string, mixed> $schema
     * @return array<string, mixed> */
    private function finish(string $conversationId, array $state, array $schema): array
    {
        $this->close($conversationId, $state['checkpoint_id'], 'completed', $state['answers']);

        return ['kind' => 'completed', 'form_data' => [
            'form_id' => $state['form_id'], 'version_id' => $state['version_id'],
            'answers' => $state['answers'], 'complete' => true,
        ], 'completion' => is_array($schema['completion'] ?? null) ? $schema['completion'] : []];
    }

    /** @param array<string, mixed> $answers */
    private function close(string $conversationId, string $checkpointId, string $outcome, array $answers): void
    {
        DB::table('form_flow_checkpoints')->where('id', $checkpointId)->update([
            'answers' => json_encode($answers, JSON_THROW_ON_ERROR),
            'outcome' => $outcome, 'finished_at' => DB::raw('clock_timestamp()'),
            'updated_at' => DB::raw('clock_timestamp()'),
        ]);
        $this->cache->forget('flow:'.$conversationId);
    }

    /** @return array{checkpoint_id: string, form_id: string, version_id: string, mode: string, language: string, answers: array<string, mixed>, attempts: array<string, int>}|null */
    private function rebuildFromCheckpoint(string $conversationId): ?array
    {
        /** @var object{id: string, form_id: string, version_id: string, mode: string, language: string, answers: string}|null $row */
        $row = DB::table('form_flow_checkpoints')->where('conversation_id', $conversationId)->whereNull('outcome')
            ->first(['id', 'form_id', 'version_id', 'mode', 'language', 'answers']);
        if ($row === null) {
            return null;
        }
        /** @var array<string, mixed> $answers */
        $answers = json_decode($row->answers, true, 16, JSON_THROW_ON_ERROR);

        return [
            'checkpoint_id' => $row->id, 'form_id' => $row->form_id, 'version_id' => $row->version_id,
            'mode' => $row->mode, 'language' => $row->language, 'answers' => $answers, 'attempts' => [],
        ];
    }

    /** @param array<string, mixed> $state */
    private function putState(string $conversationId, array $state): void
    {
        $this->cache->put('flow:'.$conversationId, $state, self::TTL_SECONDS, 'form.submitted');
    }

    /** The next unanswered VISIBLE field, in step order — one field per message.
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $answers
     * @return array{0: int, 1: array<mixed>}|null */
    private function nextField(array $schema, array $answers): ?array
    {
        foreach (is_array($schema['steps'] ?? null) ? array_values($schema['steps']) : [] as $stepIndex => $step) {
            if (! is_array($step) || ! is_array($step['fields'] ?? null)) {
                continue;
            }
            if (is_array($step['visible_when'] ?? null) && ! ConditionEval::holds($step['visible_when'], $answers)) {
                continue;
            }
            foreach ($step['fields'] as $field) {
                if (! is_array($field) || ! ConditionEval::visible($field, $answers)) {
                    continue;
                }
                $key = ConditionEval::keyOf($field);
                if ($key !== null && ! array_key_exists($key, $answers)) {
                    // Optional fields still get ASKED (skip records an explicit '').
                    return [$stepIndex, $this->withDefinition($field)];
                }
            }
        }

        return null;
    }

    /**
     * A field that refers to a custom field (FR-20) carries only the key. Its words, type and options
     * stand in the definition; without them the customer would read the raw key.
     *
     * @param  array<mixed>  $field
     * @return array<mixed>
     */
    private function withDefinition(array $field): array
    {
        if (! is_string($field['ref'] ?? null)) {
            return $field;
        }
        /** @var object{id: string, label: string, type: string, validation: string}|null $definition */
        $definition = DB::table('field_definitions')->where('entity', 'ticket')->where('key', $field['ref'])->first(['id', 'label', 'type', 'validation']);
        if ($definition === null) {
            return $field;
        }
        $options = DB::table('field_definition_options')->where('field_id', $definition->id)->where('active', true)->orderBy('position')->pluck('label', 'value')
            ->map(static fn (mixed $label, string|int $value): array => ['value' => (string) $value, 'label' => is_string($label) ? json_decode($label, true) : null])->all();

        return $field + [
            'label' => json_decode($definition->label, true),
            'type' => $definition->type,
            'validation' => json_decode($definition->validation, true),
            'options' => array_values($options),
        ];
    }

    /**
     * @param  array<mixed>  $field
     * @return list<array{value: string, label: string}> what can be chosen, best label first: this language, any other, the value
     */
    private static function optionsOf(array $field, string $language): array
    {
        if (($field['type'] ?? null) === 'checkbox') {
            return [
                ['value' => 'true', 'label' => (string) __('workflow.flow.yes', [], $language)],
                ['value' => 'false', 'label' => (string) __('workflow.flow.no', [], $language)],
            ];
        }
        $choices = [];
        foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $option) {
            if (is_array($option) && is_string($option['value'] ?? null)) {
                $choices[] = ['value' => $option['value'], 'label' => self::inLanguage($option['label'] ?? null, $language) ?? $option['value']];
            }
        }

        return $choices;
    }

    private static function inLanguage(mixed $texts, string $language): ?string
    {
        $texts = is_array($texts) ? array_filter($texts, static fn (mixed $text): bool => is_string($text) && trim($text) !== '') : [];
        $text = $texts[$language] ?? $texts['en'] ?? array_values($texts)[0] ?? null;

        return is_string($text) ? $text : null;
    }

    /** The render contract for one field: FR-21's mode split is DATA.
     * @param  array{mode: string, language: string}  $state
     * @param  array{0: int, 1: array<mixed>}|null  $slot
     * @return array<string, mixed> */
    private function promptFor(array $state, ?array $slot): array
    {
        if ($slot === null) {
            return ['kind' => 'prompt', 'field' => null];
        }
        $field = $slot[1];
        $language = $state['language'];
        $label = self::inLanguage($field['label'] ?? null, $language);
        $help = self::inLanguage($field['help'] ?? null, $language);
        $prompt = [
            'kind' => 'prompt', 'field' => ConditionEval::keyOf($field),
            'type' => is_string($field['type'] ?? null) ? $field['type'] : 'text',
            'text' => $label ?? (string) ConditionEval::keyOf($field),
            'help' => $help,
            'required' => ($field['required'] ?? false) === true,
        ];
        $choices = self::optionsOf($field, $language);
        if ($choices !== []) {
            if ($state['mode'] === 'direct') {
                $prompt['buttons'] = $choices;         // inline buttons
            } else {
                // Business mode: numbered text — the customer replies with a number.
                $prompt['numbered'] = array_map(
                    static fn (int $i, array $choice): string => ($i + 1).'. '.$choice['label'],
                    array_keys($choices), $choices,
                );
                $prompt['choices'] = $choices;
                $prompt['instruction_key'] = 'workflow.flow.choose_number';
            }
        }

        return $prompt;
    }

    /** Validate + normalize one answer; null = invalid (drives the friendly retry).
     * @param  array<mixed>  $field
     * @param  array{text?: string, choice?: string, file?: string}  $input */
    private function extract(array $field, array $input, string $mode): ?string
    {
        $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
        $optional = ($field['required'] ?? false) !== true;
        if ($type === 'file') {
            // Native photo/document: the opaque media ref (Doc 04's A-26 shape).
            if (is_string($input['file'] ?? null) && $input['file'] !== '') {
                return $input['file'];
            }

            // Optional file may be skipped with an empty text.
            return $optional && ($input['text'] ?? null) === '' ? '' : null;
        }
        $values = array_column(self::optionsOf($field, 'en'), 'value');
        if ($values !== []) {
            if ($optional && ($input['text'] ?? null) === '') {
                return ''; // left out
            }
            $picked = $input['choice'] ?? null;
            if ($picked === null && $mode === 'business' && is_string($input['text'] ?? null)) {
                // Numbered-text mode: "2" picks the second option.
                $index = (int) trim($input['text']) - 1;
                $picked = $values[$index] ?? null;
            }

            return is_string($picked) && in_array($picked, $values, true) ? $picked : null;
        }
        $text = is_string($input['text'] ?? null) ? trim($input['text']) : null;
        if ($text === null || ($text === '' && ! $optional)) {
            return null;
        }
        if ($text === '') {
            return '';      // an optional field skipped with an empty reply
        }
        $valid = match ($type) {
            'number' => is_numeric($text),
            'email' => filter_var($text, FILTER_VALIDATE_EMAIL) !== false,
            'phone' => preg_match('/^\+?[0-9][0-9 \-()]{5,20}$/', $text) === 1,
            'url' => filter_var($text, FILTER_VALIDATE_URL) !== false,
            default => true,
        };
        $validation = is_array($field['validation'] ?? null) ? $field['validation'] : [];
        $regex = is_string($validation['regex'] ?? null) ? $validation['regex'] : null;
        if ($valid && $regex !== null) {
            $valid = preg_match('/'.str_replace('/', '\/', $regex).'/u', $text) === 1;
        }

        return $valid ? $text : null;
    }
}
