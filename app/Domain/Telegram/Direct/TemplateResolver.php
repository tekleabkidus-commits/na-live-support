<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * FR-28: per-bot per-language operator template content with {{variable}}
 * interpolation. Variables whose data source EXISTS resolve from the passed
 * context; {{queue_wait}} is Doc 11's `QueueWaitVariable` band phrase since S11
 * step 8 (P-C4) — the call site passes it; the seam fixture it once resolved
 * through is retired (the plan's obligation 7, closed).
 */
final class TemplateResolver
{
    public function __construct(private readonly ShippedTemplates $shipped) {}

    /** FR-28 / §8's six message kinds — "complete" for the /language gate. */
    public const REQUIRED_KEYS = [
        'greeting', 'off_hours', 'handoff', 'resolved_csat', 'redirect', 'window_guidance',
    ];

    /**
     * Sent when the customer asked for nothing. So they are off until the company has saved words of its own, in any
     * language: a deploy must not start to write to people (ADR 0080). Until then the shipped words are a proposal.
     */
    public const SWITCHED = ['off_hours', 'resolved_csat', 'redirect'];

    /**
     * Seam fixtures for variables whose data source is unbuilt. Each is
     * STATED here, not blank — when the owning module lands, its real value
     * replaces the fixture and this entry is removed.
     *
     * @var array<string, string>
     */
    private const SEAM_FIXTURES = [
        // queue_wait: RETIRED at S11 step 8 (P-C4, countersigned) — the source is Doc 11's
        // `Routing/Estimator/QueueWaitVariable::forConversation()` (the band phrase, SEC-05);
        // the handoff/off-hours call site passes it as a real variable when it renders.
    ];

    /**
     * Render a bot's template in a language with the given real variables.
     * Without the company's own wording the shipped one is in force, for a
     * message that is on (ADR 0080). Null: this message is off, or there are
     * no words in this language and the caller goes on to the next (C-08).
     *
     * @param  array<string, string|Closure(): string>  $variables  real data sources (e.g. first_name);
     *                                                              a closure is asked only when the text uses it
     */
    public function render(string $botId, string $language, string $key, array $variables): ?string
    {
        $body = $this->own($botId, $language, $key)
            ?? ($this->isOn($botId, $key) ? $this->shipped->text($botId, $language, $key) : null);
        if ($body === null) {
            return null;
        }

        $resolved = $variables + self::SEAM_FIXTURES;

        return (string) preg_replace_callback(
            '/\{\{\s*(\w+)\s*\}\}/',
            static function (array $m) use ($resolved): string {
                $value = $resolved[$m[1]] ?? '{{'.$m[1].'}}';

                return $value instanceof Closure ? $value() : $value;
            },
            $body,
        );
    }

    /** The company's own words as they are saved, or null. */
    public function own(string $botId, string $language, string $key): ?string
    {
        $body = DB::table('telegram_templates')->where('bot_id', $botId)->where('language', $language)->where('template_key', $key)->value('body');

        return is_string($body) ? $body : null;
    }

    public function isOn(string $botId, string $key): bool
    {
        return ! in_array($key, self::SWITCHED, true)
            || DB::table('telegram_templates')->where('bot_id', $botId)->where('template_key', $key)->exists();
    }

    /**
     * §14: the messages a customer of this language would not get, by key. An empty list is a complete set. A message
     * that is off is missed by nobody, but a business-mode bot without its redirect is not complete (FR-05); no
     * other bot ever sends that one.
     *
     * @return list<string>
     */
    public function missing(string $botId, string $language): array
    {
        $sendsRedirect = DB::table('telegram_bots')->where('id', $botId)->value('mode') === 'business';

        return array_values(array_filter(
            self::REQUIRED_KEYS,
            fn (string $key): bool => ($key === 'redirect' ? $sendsRedirect : $this->isOn($botId, $key))
                && $this->render($botId, $language, $key, []) === null,
        ));
    }
}
