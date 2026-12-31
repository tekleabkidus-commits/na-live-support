<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Domain\Ai\Honesty\Disclosure;
use App\Domain\Ai\Pipeline\ChatbotEnablement;
use App\Domain\Conversations\Inbound\SelfService;
use App\Domain\Csat\ResponseIngest;
use App\Domain\Kb\Analytics\UsageEvents;
use App\Domain\Kb\Telegram\KbFlowRenderer;
use App\Models\Conversation;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The bot's own answers (Doc 05 FR-25/FR-27, Doc 10 FR-19, Doc 12 FR-21/FR-25).
 *
 * TWO WAYS IN: a message that IntentReader took (answer(), from BotTurnConsumer) and a pressed inline
 * button (ButtonPress calls choose() and target()).
 *
 * ONCE (C-09): the answer and the mark `done` on the message are one transaction, under the lock of
 * the conversation, and every text has a key made from the message or the press. IN ORDER: the
 * questions of a form live from it, so whoever comes first answers the older messages of the chat too.
 */
final class BotTurn
{
    /** How far back an unanswered message is still answered with a newer one; TicketlessSweep has the rest. */
    private const OLDER_ONES_SECONDS = 60;

    /** One redirect for a customer who writes five lines in a row. */
    private const REDIRECT_AGAIN_SECONDS = 60;

    /** Telegram refuses a message with more than 100 buttons, and nobody reads that far. */
    private const ARTICLES_SHOWN = 50;

    public function __construct(
        private readonly BotReply $reply,
        private readonly CustomerLanguage $languages,
        private readonly OperatorTexts $texts,
        private readonly PublishedMenu $menus,
        private readonly Offers $offers,
        private readonly CommandHandler $commands,
        private readonly FormDialogue $forms,
        private readonly KbFlowRenderer $articles,
        private readonly UsageEvents $usage,
        private readonly ResponseIngest $survey,
        private readonly ChatbotEnablement $chatbot,
        private readonly Disclosure $assistant,
    ) {}

    public function answer(string $messageId): void
    {
        foreach ([...$this->olderOnes($messageId), $messageId] as $next) {
            DB::transaction(fn () => $this->answerOne($next));
        }
    }

    /**
     * What happens when the customer picks a choice of an offer (a typed number or a pressed button).
     *
     * @param  array{id: string, choices: list<array<string, mixed>>, form: array<string, mixed>, token: string|null}  $offer
     * @param  string  $key  the idempotency key of the answer
     */
    public function choose(Conversation $conversation, array $offer, int $n, string $key, ?string $messageId): bool
    {
        $choice = $offer['choices'][$n - 1] ?? null;
        if ($choice === null) {
            return false;
        }
        $ref = is_string($choice['ref'] ?? null) ? $choice['ref'] : '';

        match ($choice['act'] ?? null) {
            'target' => $this->target($conversation, $ref, $key, $messageId),
            'article' => $this->article($conversation, $ref, $key),
            'language' => $this->setLanguage($conversation, $ref, $key),
            'human' => $this->human($conversation, $messageId),
            'score' => $this->score($conversation, is_string($offer['form']['prompt'] ?? null) ? $offer['form']['prompt'] : $offer['id'],
                (string) $offer['token'], is_int($choice['score'] ?? null) ? $choice['score'] : 0, $key),
            'form' => $this->form($conversation, $offer['form'], ['choice' => $ref], $key, $messageId),
            'form_skip' => $this->form($conversation, $offer['form'], ['text' => ''], $key, $messageId),
            default => null,
        };

        return true;
    }

    /** FR-27: the target behind a menu button, through the indirection table (SEC-05). */
    public function target(Conversation $conversation, string $targetKey, string $key, ?string $messageId): void
    {
        /** @var object{target_type: string, target_ref: string|null}|null $target */
        $target = DB::table('telegram_flow_targets')->where('bot_id', $conversation->channel_ref_id)->where('key', $targetKey)
            ->first(['target_type', 'target_ref']);
        $ref = (string) $target?->target_ref;
        if ($target?->target_type !== 'human_handoff') {
            $this->forms->leave($conversation); // a person gets what was filled in so far; nobody else does
        }

        match ($target?->target_type) {
            'human_handoff' => $this->human($conversation, $messageId),
            'ai_chat' => $this->say($conversation, $key, 'free_chat', 'free_chat'),
            'url' => $this->link($conversation, $targetKey, $ref, $key),
            'form' => $this->startForm($conversation, $ref, $key),
            'kb_article' => $this->article($conversation, $ref, $key),
            'kb_category' => $this->category($conversation, $ref, $key),
            'kb_flow' => DB::table('kb_categories')->where('id', $ref)->exists()
                ? $this->category($conversation, $ref, $key)
                : $this->article($conversation, $ref, $key),
            default => $this->unavailable($conversation, $targetKey, 'no_target', $key),
        };
    }

    /**
     * Doc 12 FR-25/EC-11: one score for each survey, changed within the hour, and a polite word when
     * it is too late.
     *
     * @return string what became of it: ResponseIngest's state, or `same` for the same score again
     */
    public function score(Conversation $conversation, string $promptId, string $token, int $score, string $key): string
    {
        $survey = DB::table('surveys')->where('token_hash', hash('sha256', $token))->where('conversation_id', $conversation->identifier())->value('id');
        if (! is_string($survey)) {
            return 'unknown';
        }
        $before = $this->scoreOf($survey);
        if ($before === $score) {
            return 'same'; // pressed twice, or the update came twice: no second `csat.received`
        }

        $result = $this->survey->capture($token, $score);
        if ($result['state'] === 'window_closed') {
            $this->reply->send($conversation, $this->languages->of($conversation), $key, 'survey_closed', $this->words('workflow.csat.window_closed', $conversation));
        } elseif ($result['state'] === 'locked') {
            $this->say($conversation, $key, 'survey_locked', 'survey_saved');
        } elseif ($result['state'] === 'scored') {
            $comment = ($result['comment_prompt'] ?? false) === true;
            $line = match (true) {
                $before !== null => 'telegram.bot.survey_saved',
                $comment => 'telegram.bot.survey_comment',
                default => 'workflow.csat.thanks',
            };
            // A second number right after the first is a better score, not a new question: this message
            // keeps the five choices, without drawing them again (FR-25: changed within the hour).
            $this->reply->send($conversation, $this->languages->of($conversation), $before === null ? 'csat-thanks:'.$promptId : $key,
                'survey_thanks', $this->words($line, $conversation), extra: [
                    'choices' => SurveyPrompt::choices(),
                    'token' => $token,
                    'expects' => $comment ? 'comment' : null,
                    'form' => ['survey_id' => $survey, 'prompt' => $promptId],
                ]);
        }

        return $result['state'];
    }

    private function answerOne(string $messageId): void
    {
        /** @var object{conversation_id: string, body: string|null, kind: string}|null $message */
        $message = DB::table('messages')->where('id', $messageId)->first(['conversation_id', 'body', 'kind']);
        $conversation = $message === null ? null : Conversation::query()->whereKey($message->conversation_id)->lockForUpdate()->first();
        $mark = SelfService::markOf($messageId); // read under the lock
        if ($message === null || $conversation === null || $mark === null || ($mark['done'] ?? false) === true) {
            return;
        }

        $this->unlessBlocked($conversation, fn () => $this->perform($conversation, $mark, $messageId, $message->kind, trim((string) $message->body)));
        SelfService::done($messageId);
    }

    /** @param array<string, mixed> $mark */
    private function perform(Conversation $conversation, array $mark, string $messageId, string $kind, string $body): void
    {
        $key = 'tgbot:'.$messageId;
        $offer = is_string($mark['offer'] ?? null) ? $this->offers->byId($conversation, $mark['offer']) : null;

        match ($mark['act'] ?? null) {
            'start' => $this->greet($conversation, $key),
            'menu' => $this->menu($conversation, $key),
            'status' => $this->status($conversation, $key),
            'language' => $this->offerLanguages($conversation, $key),
            'human' => $this->human($conversation, $messageId),
            'redirect' => $this->redirect($conversation, $key),
            'target' => $this->target($conversation, is_string($mark['key'] ?? null) ? $mark['key'] : '', $key, $messageId),
            'choice' => $offer === null ? null : $this->choose($conversation, $offer, is_int($mark['n'] ?? null) ? $mark['n'] : 0, $key, $messageId),
            'comment' => $offer === null ? null : $this->comment($conversation, $offer['form'], $body, $key),
            'form' => $offer === null ? null : $this->form($conversation, $offer['form'], FormDialogue::input($kind, $body, $messageId, $offer['form']), $key, $messageId),
            default => null,
        };
    }

    /** FR-25 /start: the operator's greeting with the menu under it. */
    private function greet(Conversation $conversation, string $key): void
    {
        $this->forms->leave($conversation);
        $keyboard = $this->keyboard($conversation);
        $text = $this->texts->text($conversation, 'greeting');
        $author = 'system';

        // Doc 09 FR-19a: where the assistant is on, its own first greeting says that it is one. A
        // person who has the ticket is not greeted over.
        if ($text === null && $conversation->open_ticket_id === null
            && $this->chatbot->enabledFor('chatbot', $conversation->channel, $conversation->channel_ref_id)) {
            [$text, $author] = [$this->assistant->greeting($this->languages->of($conversation)), 'ai'];
        }
        if ($text === null && $keyboard !== []) {
            $text = $this->words('telegram.bot.menu', $conversation);
        }
        if ($text === null) {
            return; // the operator set up nothing: the bot says nothing of its own
        }

        $this->reply->send($conversation, $this->languages->of($conversation), $key, 'greeting', $text, keyboard: $keyboard, author: $author);
    }

    /** FR-25/FR-27: a reply keyboard in the bot's own chat, a numbered text on a business account. */
    private function menu(Conversation $conversation, string $key): void
    {
        $this->forms->leave($conversation);
        $rows = $this->menus->rows($conversation->channel_ref_id, $this->languages->chain($conversation));
        if ($rows === null) {
            $this->say($conversation, $key, 'no_menu', 'no_menu');

            return;
        }

        $business = BotReply::onBusinessLine($conversation);
        $this->reply->send($conversation, $this->languages->of($conversation), $key, 'menu', $this->words('telegram.bot.menu', $conversation),
            choices: $business ? array_map(
                static fn (array $button): array => ['text' => $button['label'], 'act' => 'target', 'ref' => $button['target_key']],
                array_merge(...$rows),
            ) : [],
            keyboard: self::labels($rows));
    }

    /** FR-25 /status: this customer's own tickets, in plain words. */
    private function status(Conversation $conversation, string $key): void
    {
        $tickets = $this->commands->status($conversation->identifier());
        $language = $this->languages->of($conversation);
        $blocks = [];
        foreach (['open' => 'status_open', 'recent' => 'status_recent'] as $group => $title) {
            if ($tickets[$group] === []) {
                continue;
            }
            $lines = [__('telegram.bot.'.$title, [], $language)];
            foreach ($tickets[$group] as $ticket) {
                $word = match ($ticket['ticket_status']) {
                    'pending_customer' => 'status_waits_for_you',
                    'resolved', 'closed' => 'status_solved',
                    default => 'status_in_work',
                };
                $lines[] = __('telegram.bot.status_line', ['number' => $ticket['number'], 'state' => __('telegram.bot.'.$word, [], $language)], $language);
            }
            $blocks[] = implode("\n", $lines);
        }

        $this->reply->send($conversation, $language, $key, 'status', $blocks === [] ? $this->words('telegram.bot.status_none', $conversation) : implode("\n\n", $blocks));
    }

    /** FR-25 /language, §14: only the languages whose texts are complete. */
    private function offerLanguages(Conversation $conversation, string $key): void
    {
        $codes = $this->commands->availableLanguages($conversation->channel_ref_id);
        if (count($codes) < 2) {
            $this->say($conversation, $key, 'language', 'language_only_one');

            return;
        }

        $this->reply->send($conversation, $this->languages->of($conversation), $key, 'language', $this->words('telegram.bot.language_pick', $conversation),
            choices: array_map(static fn (string $code): array => ['text' => self::languageName($code), 'act' => 'language', 'ref' => $code], $codes));
    }

    private function setLanguage(Conversation $conversation, string $code, string $key): void
    {
        // The list may have changed since it was shown.
        if (! in_array($code, $this->commands->availableLanguages($conversation->channel_ref_id), true)) {
            $this->unavailable($conversation, $code, 'language_not_complete', $key);

            return;
        }
        $this->languages->choose($conversation, $code);
        $this->reply->send($conversation, $code, $key, 'language_set', (string) __('telegram.bot.language_set', ['language' => self::languageName($code)], $code),
            keyboard: $this->keyboard($conversation));
    }

    /** FR-25 /human: the request is an event; HandoffRequest makes the ticket and answers (Doc 09 FR-12). */
    private function human(Conversation $conversation, ?string $messageId): void
    {
        $this->commands->human($conversation->identifier(), $conversation->external_chat_id, $messageId, $this->forms->handOver($conversation));
    }

    /** FR-05/BR-06: the bot is not the support line; the text says who is, with a link to press. */
    private function redirect(Conversation $conversation, string $key): void
    {
        $said = DB::table('messages')->where('conversation_id', $conversation->identifier())->where('direction', 'out')
            ->whereRaw("channel_meta->'bot'->>'says' = 'redirect'")
            ->whereRaw('created_at > clock_timestamp() - make_interval(secs => ?)', [self::REDIRECT_AGAIN_SECONDS])->exists();
        $text = $said ? null : $this->texts->text($conversation, 'redirect');
        if ($text !== null) {
            $this->reply->send($conversation, $this->languages->of($conversation), $key, 'redirect', $text);
        }
    }

    /** FR-27 URL target: https only, whatever stands in the table. */
    private function link(Conversation $conversation, string $targetKey, string $url, string $key): void
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            $this->unavailable($conversation, $targetKey, 'url_not_https', $key);

            return;
        }
        $this->reply->send($conversation, $this->languages->of($conversation), $key, 'link',
            (string) __('telegram.bot.link', ['url' => $url], $this->languages->of($conversation)),
            links: [['text' => $this->words('telegram.bot.link_open', $conversation), 'url' => $url]]);
    }

    /**
     * Doc 10 FR-19/BR-04: a numbered list of the category's published articles. In the bot's own
     * chat the numbers are buttons.
     */
    private function category(Conversation $conversation, string $categoryId, string $key): void
    {
        $chain = $this->languages->chain($conversation);
        $flow = $this->articles->forCategory($categoryId, $chain);
        if ($flow['empty_key'] !== null) {
            $this->reply->send($conversation, $chain[0], $key, 'category', $this->words($flow['empty_key'], $conversation));

            return;
        }
        $names = is_array($flow['title']) ? $flow['title'] : [];
        $name = '';
        foreach ([...$chain, ...array_keys($names)] as $language) {
            if ($name === '' && is_string($names[$language] ?? null)) {
                $name = $names[$language];
            }
        }

        $this->reply->send($conversation, $chain[0], $key, 'category', (string) __($flow['title_key'], ['name' => $name], $chain[0]),
            choices: array_map(static fn (array $option): array => ['text' => $option['title'], 'act' => 'article', 'ref' => $option['article_id']],
                array_slice($flow['options'], 0, self::ARTICLES_SHOWN)));
    }

    /**
     * Doc 10 FR-19/BR-04: title and summary, never the whole article. The contract also has a "read
     * more" link, `/kb/{language}/{slug}`; no page of the platform answers there for a customer yet,
     * so the link is left out: a dead link is worse than none. A person is one press away instead.
     */
    private function article(Conversation $conversation, string $articleId, string $key): void
    {
        $chain = $this->languages->chain($conversation);
        $article = $this->articles->forArticle($articleId, $chain);
        if ($article['tombstone_key'] !== null) {
            $this->reply->send($conversation, $chain[0], $key, 'article_gone', $this->words($article['tombstone_key'], $conversation));

            return;
        }
        $variantId = $this->articles->viewedVariantId($articleId, $chain);
        if ($variantId !== null) {
            $this->usage->viewed($variantId, 'telegram', $conversation->identifier());
        }

        $summary = trim((string) $article['summary']);
        if ($summary === '') {
            // The editor wrote none. The article's own text stays out of the chat (BR-04).
            $summary = $this->words('telegram.bot.article_no_summary', $conversation);
        }
        $this->reply->send($conversation, $chain[0], $key, 'article', $article['title']."\n\n".$summary,
            choices: [['text' => $this->words('telegram.bot.talk_to_person', $conversation), 'act' => 'human']]);
    }

    private function startForm(Conversation $conversation, string $formId, string $key): void
    {
        $prompt = $this->forms->start($conversation, $formId, $this->languages->of($conversation));
        if ($prompt === null) {
            $this->unavailable($conversation, $formId, 'form_not_published', $key);

            return;
        }
        $this->ask($conversation, $prompt, $key);
    }

    /**
     * @param  array<string, mixed>  $form
     * @param  array{text?: string, choice?: string, file?: string}  $input
     */
    private function form(Conversation $conversation, array $form, array $input, string $key, ?string $messageId): void
    {
        $next = $this->forms->answer($conversation, $form, $input, $key);
        if ($next === null) {
            return; // the form ended in the same moment; the words stand in the thread, and its ticket is on the way
        }
        if ($next['finished'] !== null) {
            // Doc 09 FR-12 "form completion routed to human by design": ticket and answer come from there.
            $this->commands->human($conversation->identifier(), $conversation->external_chat_id, $messageId, $next['finished']);

            return;
        }
        $this->ask($conversation, $next, $key);
    }

    /** @param array{language: string, text: string, choices: list<array<string, mixed>>, numbers: bool, form: array<string, mixed>} $prompt */
    private function ask(Conversation $conversation, array $prompt, string $key): void
    {
        $this->reply->send($conversation, $prompt['language'], $key, 'form', $prompt['text'], $prompt['choices'], $prompt['numbers'],
            extra: ['expects' => 'form', 'form' => $prompt['form']]);
    }

    /** @param array<string, mixed> $form */
    private function comment(Conversation $conversation, array $form, string $comment, string $key): void
    {
        $surveyId = is_string($form['survey_id'] ?? null) ? $form['survey_id'] : '';
        $prompt = $this->offers->byId($conversation, is_string($form['prompt'] ?? null) ? $form['prompt'] : '');
        $score = $this->scoreOf($surveyId);
        if ($prompt === null || $prompt['token'] === null || $score === null || $comment === '') {
            return;
        }
        $state = $this->survey->capture($prompt['token'], $score, $comment)['state'];
        if ($state === 'scored') {
            $this->reply->send($conversation, $this->languages->of($conversation), $key, 'survey_comment', $this->words('workflow.csat.thanks', $conversation));
        } elseif ($state === 'locked') {
            $this->say($conversation, $key, 'survey_locked', 'survey_saved');
        }
    }

    private function scoreOf(string $surveyId): ?int
    {
        $score = DB::table('survey_responses')->where('survey_id', $surveyId)->value('score');

        return is_numeric($score) ? (int) $score : null;
    }

    private function unavailable(Conversation $conversation, string $what, string $reason, string $key): void
    {
        Log::warning('telegram menu target cannot be shown', [
            'metric' => 'telegram.target.unavailable',
            'bot_id' => $conversation->channel_ref_id,
            'target' => $what,
            'reason' => $reason,
        ]);
        $this->say($conversation, $key, 'unavailable', 'unavailable');
    }

    private function say(Conversation $conversation, string $key, string $says, string $line): void
    {
        $this->reply->send($conversation, $this->languages->of($conversation), $key, $says, $this->words('telegram.bot.'.$line, $conversation));
    }

    private function words(string $langKey, Conversation $conversation): string
    {
        return (string) __($langKey, [], $this->languages->of($conversation));
    }

    /** @return list<list<string>> */
    private function keyboard(Conversation $conversation): array
    {
        return self::labels($this->menus->rows($conversation->channel_ref_id, $this->languages->chain($conversation)) ?? []);
    }

    /**
     * @param  list<list<array{label: string, target_key: string}>>  $rows
     * @return list<list<string>>
     */
    private static function labels(array $rows): array
    {
        return array_map(static fn (array $row): array => array_column($row, 'label'), $rows);
    }

    /** A language is offered under its own name: who cannot read this one still finds his. */
    private static function languageName(string $code): string
    {
        $name = __('telegram.bot.language_name', [], $code);

        return is_string($name) && in_array($code, ['en', 'am'], true) ? $name : strtoupper($code);
    }

    /** @return list<string> messages of this chat that came before this one and are not answered yet, oldest first */
    private function olderOnes(string $messageId): array
    {
        /** @var list<string> */
        return array_column(DB::select(
            <<<'SQL'
                SELECT older.id FROM messages asked JOIN messages older ON older.conversation_id = asked.conversation_id
                 WHERE asked.id = ?
                   AND older.channel_meta->'self_service' IS NOT NULL AND older.channel_meta->'self_service'->>'done' IS NULL
                   AND (older.created_at, older.id) < (asked.created_at, asked.id)
                   AND older.created_at > asked.created_at - make_interval(secs => ?)
                 ORDER BY older.created_at, older.id
                SQL,
            [$messageId, self::OLDER_ONES_SECONDS],
        ), 'id');
    }

    /** Doc 04 BR-02: blocked since the message came in. Then the bot is silent, like everybody. */
    private function unlessBlocked(Conversation $conversation, callable $answer): void
    {
        try {
            $answer();
        } catch (DomainException $refused) {
            if (! str_starts_with($refused->getMessage(), 'conversation_blocked') && ! str_starts_with($refused->getMessage(), 'customer_blocked')) {
                throw $refused;
            }
        }
    }
}
