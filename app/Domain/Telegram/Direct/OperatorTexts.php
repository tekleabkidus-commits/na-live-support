<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Domain\Customers\Profile\CustomerNames;
use App\Domain\Macros\MacroGuard;
use App\Domain\Routing\Estimator\QueueWaitVariable;
use App\Domain\Routing\Hours\HoursContract;
use App\Domain\Routing\Intake\TenantDefaultDepartment;
use App\Models\Conversation;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * FR-28 at the moment of use: the operator's text for this bot, in the customer's language, else in
 * the next language of the chain (C-08), with both variables filled in. No text: null, and the
 * caller says nothing or falls back to its own platform text. Nobody ever reads a raw key or a
 * `{{variable}}`.
 */
final class OperatorTexts
{
    /** Stands for "no name" while the text is filled in, so that the space before it goes too. */
    private const NO_NAME = "\u{0001}";

    public function __construct(
        private readonly TemplateResolver $templates,
        private readonly CustomerLanguage $languages,
        private readonly QueueWaitVariable $queueWait,
        private readonly HoursContract $hours,
        private readonly TenantDefaultDepartment $department,
        private readonly CustomerNames $names,
    ) {}

    public function text(Conversation $conversation, string $key, ?string $language = null): ?string
    {
        return $this->find($conversation, $key, $language)['text'] ?? null;
    }

    /** @return array{text: string, language: string}|null the text, and the language it was found in */
    public function find(Conversation $conversation, string $key, ?string $language = null): ?array
    {
        if (! Str::isUuid($conversation->channel_ref_id)) {
            return null; // a chat of no bot of ours
        }
        foreach ($this->languages->chain($conversation, $language) as $candidate) {
            $body = $this->templates->render($conversation->channel_ref_id, $candidate, $key, [
                'first_name' => fn (): string => $this->firstName($conversation) ?? self::NO_NAME,
                'queue_wait' => fn (): string => $this->queueWait->forConversation($conversation->identifier(), $candidate),
            ]);
            if ($body === null) {
                continue;
            }

            $body = trim((string) preg_replace('/\s*'.self::NO_NAME.'/u', '', $body));
            if ($body === '') {
                continue;
            }
            if (MacroGuard::unresolvedIn($body) !== []) {
                // The send door refuses such a text (Doc 12 BR-04); the next language may be whole.
                Log::warning('telegram template with an unknown variable was not used', [
                    'metric' => 'telegram.template.unknown_variable',
                    'bot_id' => $conversation->channel_ref_id,
                    'template_key' => $key,
                    'language' => $candidate,
                ]);

                continue;
            }

            return ['text' => $body, 'language' => $candidate];
        }

        return null;
    }

    /**
     * Doc 09 FR-12: one text when a person takes over. While the team is closed that is the
     * off-hours text (Doc 12 FR-13), never both.
     */
    public function handoff(Conversation $conversation, ?string $language = null): ?string
    {
        $closed = ! $this->hours->isOpen($this->department->resolve()['department_id'] ?? null, $this->hours->now());

        return ($closed ? $this->text($conversation, 'off_hours', $language) : null)
            ?? $this->text($conversation, 'handoff', $language);
    }

    /**
     * FR-23/FR-28 `window_guidance`: read by the AGENT, in the closed composer, in the agent's
     * language (§14: "You can reply here again after the customer writes back"). Nothing can be sent
     * to the customer in that state, so it is never a message.
     */
    public function windowGuidance(string $botId, string $language): ?string
    {
        foreach (array_unique([$language, 'en']) as $candidate) {
            $body = trim((string) $this->templates->render($botId, $candidate, 'window_guidance', []));
            if ($body !== '' && MacroGuard::unresolvedIn($body) === []) {
                return $body;
            }
        }

        return null;
    }

    private function firstName(Conversation $conversation): ?string
    {
        // Doc 08 FR-01. "@username" is an address, no first name.
        $name = trim((string) $this->names->of($conversation->customer_id));

        return $name === '' || str_starts_with($name, '@') ? null : explode(' ', $name)[0];
    }
}
