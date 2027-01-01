<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Domain\Forms\Runtime\TelegramFlowEngine;
use App\Models\Conversation;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Doc 12 FR-21 in the chat: one question for each message. The engine keeps the flow and checks the
 * answers; this turns what it says into a message with choices, and what the customer sends into an
 * answer.
 *
 * An answer belongs to the question it was given to. Two fast messages do not fill two fields: the
 * second was written before its question was asked, so it is left in the thread for the agent.
 */
final class FormDialogue
{
    /** Typed instead of an answer to a question that may be left out; nobody can send an empty message. */
    public const SKIP = '-';

    public function __construct(private readonly TelegramFlowEngine $engine) {}

    /** @return array{language: string, text: string, choices: list<array<string, mixed>>, numbers: bool, form: array<string, mixed>}|null null: no published form behind this id */
    public function start(Conversation $conversation, string $formId, string $language): ?array
    {
        try {
            $product = $this->engine->start($conversation->identifier(), $formId, BotReply::onBusinessLine($conversation) ? 'business' : 'direct', $language);
        } catch (DomainException) {
            return null;
        }

        return $this->question($conversation, $product);
    }

    /**
     * @param  array<string, mixed>  $form  what the question left on its message (question())
     * @param  array{text?: string, choice?: string, file?: string}  $input
     * @return array{finished: string}|array{finished: null, language: string, text: string, choices: list<array<string, mixed>>, numbers: bool, form: array<string, mixed>}|null
     *                                                                                                                                                                            null: this question is not open any more
     */
    public function answer(Conversation $conversation, array $form, array $input, string $inputId): ?array
    {
        $checkpointId = $this->openCheckpoint($conversation);
        if ($checkpointId === null || $checkpointId !== ($form['checkpoint_id'] ?? null)) {
            return null;
        }
        $waits = $this->engine->waitsFor($conversation->identifier());
        if ($waits['alive'] && $waits['field'] !== ($form['field'] ?? null) && $waits['last'] !== $inputId) {
            return null;
        }

        $product = $this->engine->handle($conversation->identifier(), $input, $inputId);
        if (in_array($product['kind'] ?? null, ['completed', 'handed_off'], true)) {
            return ['finished' => $checkpointId];
        }
        $question = $this->question($conversation, $product);

        return $question === null ? null : ['finished' => null] + $question;
    }

    /** The customer turned to something else. */
    public function leave(Conversation $conversation): void
    {
        $this->engine->abandon($conversation->identifier());
    }

    /** SS-03: a person takes over; the id of the half-filled form that goes along, if there is one. */
    public function handOver(Conversation $conversation): ?string
    {
        if ($this->openCheckpoint($conversation) === null) {
            $this->leave($conversation); // open since more than a day: not what the customer asks about now

            return null;
        }

        return $this->engine->handOffOpen($conversation->identifier());
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array{text?: string, file?: string}
     */
    public static function input(string $kind, string $body, string $messageId, array $form): array
    {
        if ($kind === 'text') {
            return ['text' => $body === self::SKIP && ($form['optional'] ?? false) === true ? '' : $body];
        }

        // The file itself is in the thread, scanned like every file (Doc 04 FR-10); the form holds
        // which message brought it.
        return (in_array($kind, ['photo', 'document'], true) ? ['file' => 'message:'.$messageId] : [])
            + ($body === '' ? [] : ['text' => $body]);
    }

    /** T-07: a flow lives for 24 hours. */
    private function openCheckpoint(Conversation $conversation): ?string
    {
        $id = DB::table('form_flow_checkpoints')->where('conversation_id', $conversation->identifier())->whereNull('outcome')
            ->whereRaw("updated_at > clock_timestamp() - interval '24 hours'")->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array{language: string, text: string, choices: list<array<string, mixed>>, numbers: bool, form: array<string, mixed>}|null
     */
    private function question(Conversation $conversation, array $product): ?array
    {
        $field = $product['field'] ?? null;
        /** @var object{id: string, language: string}|null $row */
        $row = DB::table('form_flow_checkpoints')->where('conversation_id', $conversation->identifier())->whereNull('outcome')->first(['id', 'language']);
        if (! is_string($field) || $row === null) {
            return null;
        }
        $language = $row->language;
        $optional = ($product['required'] ?? false) !== true;
        $business = BotReply::onBusinessLine($conversation);

        $lines = [];
        foreach (['recap_key', 'text_key'] as $note) {
            if (is_string($product[$note] ?? null)) {
                $lines[] = (string) __($product[$note], [], $language);
            }
        }
        $question = is_string($product['text'] ?? null) ? $product['text'] : $field;
        $help = is_string($product['help'] ?? null) ? $product['help'] : null;
        $lines[] = $help === null ? $question : $question."\n".$help;

        $choices = [];
        $offered = $product['buttons'] ?? $product['choices'] ?? [];
        foreach (is_array($offered) ? $offered : [] as $choice) {
            if (is_array($choice) && is_string($choice['value'] ?? null)) {
                $choices[] = ['text' => is_string($choice['label'] ?? null) ? $choice['label'] : $choice['value'], 'act' => 'form', 'ref' => $choice['value']];
            }
        }
        $numbers = $choices !== [];
        if (! $numbers) {
            // A typed answer. On a business account no number can stand for "leave it out": the answer
            // itself may be a number.
            if (($product['type'] ?? null) === 'file') {
                $lines[] = (string) __('telegram.bot.form_file', [], $language);
            }
            if ($optional && $business) {
                $lines[] = (string) __('telegram.bot.form_skip_hint', ['sign' => self::SKIP], $language);
            }
        }
        if ($optional && ($numbers || ! $business)) {
            $choices[] = ['text' => (string) __('telegram.bot.form_skip', [], $language), 'act' => 'form_skip'];
        }
        if (($product['kind'] ?? null) === 'offer_human' && ! $business) {
            $choices[] = ['text' => (string) __('telegram.bot.talk_to_person', [], $language), 'act' => 'human'];
        }

        return [
            'language' => $language,
            'text' => implode("\n\n", $lines),
            'choices' => $choices,
            'numbers' => $numbers,
            'form' => ['checkpoint_id' => $row->id, 'field' => $field, 'optional' => $optional],
        ];
    }
}
