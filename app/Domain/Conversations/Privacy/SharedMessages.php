<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Privacy;

use App\Domain\Privacy\SubjectExport\Subject;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The messages that the customer and the company exchanged, oldest first, a page at a time:
 * everything the customer wrote, and the public answers that went out. Internal notes are not in
 * the query (Doc 04 BR-01), nor are answers that never reached the customer.
 *
 * Both files that name an attachment walk this one list, so that "file-0007" is the same file.
 */
final class SharedMessages
{
    private const PAGE = 500;

    /** @return Generator<object{id: string, conversation: int, channel: string, at: string, author_type: string, body: string|null, media: string, edited: bool, deleted: bool}> */
    public static function of(Subject $subject): Generator
    {
        $numbers = [];
        /** @var list<object{id: string, channel: string}> $conversations */
        $conversations = DB::table('conversations')->whereIn('customer_id', $subject->customers)->orderBy('created_at')->orderBy('id')->get(['id', 'channel'])->all();
        foreach ($conversations as $i => $conversation) {
            $numbers[$conversation->id] = ['number' => $i + 1, 'channel' => $conversation->channel];
        }
        $after = null;
        do {
            /** @var list<object{id: string, conversation_id: string, at: string, author_type: string, body: string|null, media: string, edited: bool, deleted: bool}> $rows */
            $rows = DB::table('messages')->whereIn('conversation_id', array_keys($numbers))->where('is_internal', false)
                ->where(static fn (Builder $q): Builder => $q->where('direction', 'in')->orWhereIn('delivery_state', ['sent', 'delivered']))
                ->when($after !== null, static fn ($q) => $q->whereRaw('(created_at, id) > (?::timestamptz, ?::uuid)', $after ?? []))
                ->orderBy('created_at')->orderBy('id')->limit(self::PAGE)
                ->get(['id', 'conversation_id', DB::raw('created_at::text AS at'), 'author_type', 'body', DB::raw('media::text AS media'), DB::raw('edited_at IS NOT NULL AS edited'), DB::raw('deleted_at IS NOT NULL AS deleted')])->all();
            foreach ($rows as $row) {
                yield (object) ['conversation' => $numbers[$row->conversation_id]['number'], 'channel' => $numbers[$row->conversation_id]['channel'], 'id' => $row->id, 'at' => $row->at, 'author_type' => $row->author_type, 'body' => $row->body, 'media' => $row->media, 'edited' => $row->edited, 'deleted' => $row->deleted];
                $after = [$row->at, $row->id];
            }
        } while (count($rows) === self::PAGE);
    }

    /** The name of an attachment in the package. */
    public static function fileName(int $number, mixed $mime): string
    {
        $ending = is_string($mime) && preg_match('#^[a-z]+/([a-z0-9]{2,5})$#', $mime, $m) === 1 ? '.'.($m[1] === 'jpeg' ? 'jpg' : $m[1]) : '';

        return sprintf('file-%04d%s', $number, $ending);
    }
}
