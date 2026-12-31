<?php

declare(strict_types=1);

namespace App\Domain\Webchat\Transcript;

use App\Models\Conversation;
use App\Support\Settings\SettingsRepository;
use App\Support\Values\Scalar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What a visitor may read of their own chat, line by line (Doc 13 SEC-06): the rows that were
 * shown to them. Notes, held messages and deleted ones are left out in the query, so neither the
 * file nor the email can hold one. The texts of the frame are in the visitor's language, the
 * messages as they were written.
 *
 * @phpstan-type Line array{at: string, side: 'customer'|'team', name: string, text: string, files: string}
 */
final class VisitorTranscript
{
    public function __construct(private readonly SettingsRepository $settings) {}

    /** @return list<Line> */
    public function lines(Conversation $conversation, string $language): array
    {
        $zone = $this->zone();
        $mode = $this->settings->get('widget.agent_identity');
        $rows = DB::table('messages')
            ->where('tenant_id', $conversation->getAttribute('tenant_id'))
            ->where('conversation_id', $conversation->identifier())
            ->where('is_internal', false)
            ->where('quarantined', false)
            ->whereNull('deleted_at')
            ->orderBy('created_at')->orderBy('id')
            ->get(['created_at', 'author_type', 'author_id', 'body', 'media']);

        $lines = [];
        $known = [];
        foreach ($rows as $row) {
            $media = is_string($row->media) ? json_decode($row->media, true) : [];
            $lines[] = [
                'at' => CarbonImmutable::parse(Scalar::text($row->created_at), 'UTC')->setTimezone($zone)->format('H:i'),
                'side' => $row->author_type === 'customer' ? 'customer' : 'team',
                'name' => match ($row->author_type) {
                    'customer' => self::say($language, 'you'),
                    'ai' => self::say($language, 'assistant'),
                    'agent' => $this->staff($row->author_id, $mode, $known) ?? self::say($language, 'team'),
                    default => self::say($language, 'system'),
                },
                'text' => is_string($row->body) ? $row->body : '',
                'files' => is_array($media) && $media !== [] ? trans_choice('widget.transcript.attachment', count($media), ['count' => count($media)], $language) : '',
            ];
        }

        return $lines;
    }

    public function now(): string
    {
        return CarbonImmutable::now('UTC')->setTimezone($this->zone())->format('Y-m-d H:i');
    }

    /** @param array<string, string> $vars */
    public static function say(string $language, string $key, array $vars = []): string
    {
        $line = trans('widget.transcript.'.$key, $vars, $language);

        return is_string($line) ? $line : '';
    }

    private function zone(): string
    {
        $zone = $this->settings->get('tenant.display_timezone');

        return is_string($zone) && $zone !== '' ? $zone : 'UTC';
    }

    /**
     * The name of a colleague follows `widget.agent_identity` as the chat does: the first name or the team, never an email.
     *
     * @param  array<string, string|null>  $known
     */
    private function staff(mixed $id, mixed $mode, array &$known): ?string
    {
        if (! is_string($id)) {
            return null;
        }
        if (array_key_exists($id, $known)) {
            return $known[$id];
        }
        $name = $mode === 'team_name'
            ? DB::table('team_members as tm')->join('teams as tt', 'tt.id', '=', 'tm.team_id')->where('tm.user_id', $id)->value('tt.name')
            : DB::table('users')->where('id', $id)->value('name');
        $name = is_string($name) ? trim($name) : '';

        return $known[$id] = $name === '' ? null : ($mode === 'team_name' ? $name : explode(' ', $name)[0]);
    }
}
