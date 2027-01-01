<?php

declare(strict_types=1);

namespace App\Domain\Branding\Emails;

use App\Domain\Translations\TextRules;
use App\Support\Values\Scalar;
use Illuminate\Contracts\View\Factory as Views;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Words and frame become one email (Doc 16 T-02, SEC-02). The words may hold bold, italic, links
 * and line breaks, and only the ones this class puts back after it has made everything plain; a
 * value (a name, a ticket) is never more than text.
 *
 * When the layout fails the email goes out as plain text (FS-02): a reset that does not arrive is
 * an agent who cannot work.
 */
final class EmailRenderer
{
    public function __construct(private readonly Views $views) {}

    /**
     * @param  array<string, mixed>  $values  `link` is the address of the button, `chat` the lines of a chat
     */
    public function render(string $key, string $language, array $values, EmailFrame $frame): RenderedEmail
    {
        $template = EmailTemplates::get($key);
        $values['product'] = $frame->product;
        $said = array_filter($values, static fn (mixed $v): bool => is_string($v) || is_int($v));
        $say = static fn (string $name): string => (string) __("emails.{$name}", $said, $language);
        $link = Scalar::text($values['link'] ?? '');

        $subject = trim((string) preg_replace('/\s+/u', ' ', strip_tags($say("subject.{$key}"))));
        $parts = [
            'title' => $say("title.{$key}"),
            'before' => array_map(static fn (string $p): string => $say("body.{$key}.{$p}"), $template['before']),
            'after' => array_map(static fn (string $p): string => $say("body.{$key}.{$p}"), $template['after']),
            'facts' => array_values(array_filter(array_map(static fn (string $f): array => ['label' => $say('fact.'.$f), 'value' => Scalar::text($values[$f] ?? '')], $template['facts']), static fn (array $f): bool => $f['value'] !== '')),
            'chat' => $this->chat($values['chat'] ?? null, $frame, $language),
            'link' => $link,
            'action' => $link === '' ? '' : $say("action.{$key}"),
            'paste' => $link === '' ? '' : $say('link_fallback'),
        ];

        try {
            $html = $this->views->make('mail.frame', $parts + [
                'subject' => $subject, 'frame' => $frame, 'language' => $language, 'rich' => fn (string $name): string => $this->rich($name, $language, $said),
                'keys' => ['before' => array_map(static fn (string $p): string => "body.{$key}.{$p}", $template['before']), 'after' => array_map(static fn (string $p): string => "body.{$key}.{$p}", $template['after'])],
            ])->render();
        } catch (Throwable $e) {
            Log::error('an email could not be laid out and goes out as plain text', ['metric' => 'email.layout_failed', 'template' => $key, 'exception' => $e::class]);
            $html = null;
        }

        return new RenderedEmail($subject, $this->plain($parts, $frame), $html);
    }

    /**
     * The text with its allowed marks and with every value made harmless: the marks of the text are
     * kept aside while everything else is turned into plain characters.
     *
     * @param  array<string, int|string>  $said
     */
    private function rich(string $name, string $language, array $said): string
    {
        // The template of the text is asked for with its values still open, so a value can bring no marks in.
        $open = (string) preg_replace_callback('/(?<![\w:]):([a-z][a-z0-9_]*)/', static fn (array $m): string => isset($said[$m[1]]) ? "\x02".$m[1]."\x03" : $m[0], (string) __('emails.'.$name, [], $language));
        $marks = [];
        if (TextRules::isRich('emails.'.$name)) {
            $open = (string) preg_replace_callback('#</?(?:b|strong|i|em|br)\s*/?>|<a href="https://[^"\s<>]+">|</a>#i', static function (array $m) use (&$marks): string {
                $marks[] = $m[0];

                return "\x01".(count($marks) - 1)."\x01";
            }, $open);
        }
        $html = nl2br(e($open));
        $html = (string) preg_replace_callback('/\x01(\d+)\x01/', static fn (array $m): string => $marks[(int) $m[1]] ?? '', $html);

        return (string) preg_replace_callback('/\x02([a-z0-9_]+)\x03/', static fn (array $m): string => nl2br(e((string) ($said[$m[1]] ?? ''))), $html);
    }

    /** @param array{title: string, before: list<string>, after: list<string>, facts: list<array{label: string, value: string}>, chat: list<array{who: string, text: string, at: string}>, link: string, action: string, paste: string} $parts */
    private function plain(array $parts, EmailFrame $frame): string
    {
        $flat = static fn (string $text): string => trim(html_entity_decode(strip_tags((string) preg_replace(['#<br\s*/?>#i', '#<a href="(https://[^"]+)">(.*?)</a>#i'], ["\n", '$2 ($1)'], $text)), ENT_QUOTES | ENT_HTML5));
        $blocks = [$flat($parts['title']), ...array_map($flat, $parts['before'])];
        if ($parts['facts'] !== []) {
            $blocks[] = implode("\n", array_map(static fn (array $f): string => $f['label'].': '.$f['value'], $parts['facts']));
        }
        foreach ($parts['chat'] as $line) {
            $blocks[] = "{$line['who']}, {$line['at']}\n{$line['text']}";
        }
        if ($parts['link'] !== '') {
            $blocks[] = $flat($parts['action']).":\n".$parts['link'];
        }
        array_push($blocks, ...array_map($flat, $parts['after']));
        $foot = array_filter([str_replace("\n", ', ', $frame->address), $frame->legal, $frame->copyright, ...array_map(static fn (array $l): string => $l['label'].': '.$l['url'], $frame->links)]);

        return implode("\n\n", array_filter($blocks))."\n\n-- \n".implode("\n", $foot === [] ? [$frame->product] : $foot)."\n";
    }

    /** @return list<array{who: string, text: string, at: string}> */
    private function chat(mixed $lines, EmailFrame $frame, string $language): array
    {
        $chat = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (is_array($line)) {
                $who = Scalar::text($line['name'] ?? '');
                $chat[] = ['who' => $who !== '' ? $who : (($line['who'] ?? null) === 'customer' ? (string) __('widget.transcript.you', [], $language) : $frame->product), 'text' => Scalar::text($line['text'] ?? ''), 'at' => Scalar::text($line['at'] ?? '')];
            }
        }

        return $chat;
    }
}
