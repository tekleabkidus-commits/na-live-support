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
 * FR-28 at the moment of use: the text in force for this bot (TemplateResolver), in the customer's language, else in
 * the next language of the chain (C-08), with both variables filled in. Null: the message is off, and the caller
 * says nothing. Nobody ever reads a raw key or a `{{variable}}`.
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

    /** @return array{text: string, language: string, own: bool}|null the text, its language, and whether the company wrote it */
    public function find(Conversation $conversation, string $key, ?string $language = null): ?array
    {
        if (! Str::isUuid($conversation->channel_ref_id)) {
            return null; // a chat of no bot of ours
        }
        foreach ($this->languages->chain($conversation, $language) as $candidate) {
            $text = $this->filled($conversation, $key, $candidate);
            if ($text !== null) {
                return ['text' => $text, 'language' => $candidate, 'own' => $this->templates->own($conversation->channel_ref_id, $candidate, $key) !== null];
            }
        }

        return null;
    }

    private function filled(Conversation $conversation, string $key, string $language): ?string
    {
        $body = $this->templates->render($conversation->channel_ref_id, $language, $key, [
            'first_name' => fn (): string => $this->firstName($conversation) ?? self::NO_NAME,
            'queue_wait' => fn (): string => $this->queueWait->forConversation($conversation->identifier(), $language),
        ]);
        $body = trim((string) preg_replace('/\s*'.self::NO_NAME.'/u', '', (string) $body));
        if ($body === '' || MacroGuard::unresolvedIn($body) === []) {
            return $body === '' ? null : $body;
        }

        // The send door refuses such a text (Doc 12 BR-04); the next language may be whole.
        Log::warning('telegram template with an unknown variable was not used', [
            'metric' => 'telegram.template.unknown_variable',
            'bot_id' => $conversation->channel_ref_id,
            'template_key' => $key,
            'language' => $language,
        ]);

        return null;
    }

    /**
     * Doc 09 FR-12: one text when a person takes over. While the team is closed that is the
     * off-hours text (Doc 12 FR-13), never both. Null: the company wrote none, and the platform's goes out.
     */
    public function handoff(Conversation $conversation, ?string $language = null): ?string
    {
        $closed = ! $this->hours->isOpen($this->department->resolve()['department_id'] ?? null, $this->hours->now());
        $offHours = $closed ? $this->text($conversation, 'off_hours', $language) : null;
        $handoff = $offHours === null ? $this->find($conversation, 'handoff', $language) : null;

        return $offHours ?? (($handoff['own'] ?? false) ? $handoff['text'] : null);
    }

    /**
     * FR-23/FR-28 `window_guidance`: read by the AGENT, in the closed composer, in the agent's
     * language (§14: "You can reply here again after the customer writes back"). Nothing can be sent
     * to the customer in that state, so it is never a message. Null: the platform's own line stands there.
     */
    public function windowGuidance(Conversation $conversation, string $language): ?string
    {
        return $this->templates->own($conversation->channel_ref_id, $language, 'window_guidance') === null
            ? null
            : $this->filled($conversation, 'window_guidance', $language);
    }

    private function firstName(Conversation $conversation): ?string
    {
        // Doc 08 FR-01. "@username" is an address, no first name.
        $name = trim((string) $this->names->of($conversation->customer_id));

        return $name === '' || str_starts_with($name, '@') ? null : explode(' ', $name)[0];
    }
}
