<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Models\Conversation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the bot last put in front of the customer: a numbered menu, a list of articles, a form
 * question, a survey. BotReply writes it on the message it sends (`channel_meta.bot`), so the
 * thread itself is the memory: nothing to lose with a cache, nothing to expire by hand.
 *
 * A typed "2" means the second choice only while that message is still the newest one from our
 * side. Once an agent, the owner's phone or the AI has written since, "2" is an answer to them.
 *
 * @phpstan-type Offer array{id: string, choices: list<array<string, mixed>>, numbers: bool, expects: string|null, form: array<string, mixed>, token: string|null, fresh: bool, external_id: string|null}
 */
final class Offers
{
    /** @return Offer|null */
    public function latest(Conversation $conversation): ?array
    {
        $newest = $this->rows($conversation)
            ->where('kind', '<>', 'system')->where('kind', '<>', 'note')->where('is_internal', false)
            ->where(static fn (Builder $ours): Builder => $ours
                ->where(static fn (Builder $out): Builder => $out->where('direction', 'out')->whereNotIn('delivery_state', ['failed_final', 'canceled']))
                ->orWhere('author_type', 'agent'))
            ->orderByDesc('created_at')->orderByDesc('id')->first(['id', DB::raw("channel_meta->'split'->>'id' AS split")]);
        if ($newest === null) {
            return null;
        }

        // A long text left in parts (FR-16), and the first part holds what was offered.
        return is_string($newest->split)
            ? $this->from($this->rows($conversation)->whereRaw("channel_meta->'split'->>'id' = ?", [$newest->split])->whereRaw("channel_meta->'split'->>'index' = '1'"))
            : $this->byId($conversation, is_string($newest->id) ? $newest->id : '');
    }

    /** @return Offer|null */
    public function byId(Conversation $conversation, string $messageId): ?array
    {
        return $this->from($this->rows($conversation)->where('id', $messageId)->where('direction', 'out'));
    }

    /** @return Offer|null the message whose button was pressed */
    public function byTelegramId(Conversation $conversation, string $externalId): ?array
    {
        return $this->from($this->rows($conversation)->where('external_message_id', $externalId)->where('direction', 'out')
            ->orderByDesc('created_at'));
    }

    private function rows(Conversation $conversation): Builder
    {
        return DB::table('messages')->where('conversation_id', $conversation->identifier())->whereNull('deleted_at');
    }

    /** @return Offer|null */
    private function from(Builder $query): ?array
    {
        /** @var object{id: string, external_message_id: string|null, channel_meta: string|null, fresh: bool}|null $row */
        $row = $query->first(['id', 'external_message_id', 'channel_meta', DB::raw("created_at > clock_timestamp() - interval '24 hours' AS fresh")]);
        $meta = $row === null ? null : json_decode((string) $row->channel_meta, true);
        $bot = is_array($meta) ? ($meta['bot'] ?? null) : null;
        if ($row === null || ! is_array($meta) || ! is_array($bot)) {
            return null;
        }

        $choices = [];
        foreach (is_array($bot['choices'] ?? null) ? $bot['choices'] : [] as $choice) {
            /** @var array<string, mixed> $choice */
            $choice = is_array($choice) ? $choice : [];
            $choices[] = $choice;
        }
        /** @var array<string, mixed> $form */
        $form = is_array($bot['form'] ?? null) ? $bot['form'] : [];
        $token = $bot['token'] ?? (is_array($meta['csat'] ?? null) ? ($meta['csat']['token'] ?? null) : null);

        return [
            'id' => $row->id,
            'choices' => $choices,
            'numbers' => ($bot['numbers'] ?? true) === true,
            'expects' => is_string($bot['expects'] ?? null) ? $bot['expects'] : null,
            'form' => $form,
            'token' => is_string($token) ? $token : null,
            'fresh' => $row->fresh,
            'external_id' => $row->external_message_id,
        ];
    }
}
