<?php

declare(strict_types=1);

namespace App\Domain\Branding\Emails;

/**
 * The eight emails of the platform (Doc 16 FR-02, T-02; B7-S14 N03, B7-S09). Each one is a list of
 * text keys in one frame; there is no second variant of any of them, so nothing in the password
 * mail can tell whether an address has an account (Doc 02 SEC-01).
 *
 * @phpstan-type Template array{audience: 'staff'|'customer', sender: 'auth'|'notifications'|'reports', before: list<string>, after: list<string>, facts: list<string>, sample: array<string, string>}
 */
final class EmailTemplates
{
    /**
     * Drawn, translated and checked like the others, but nothing sends them yet: the report belongs to
     * Doc 15, and a customer has no mail address on this platform. Who sends one takes it out of here.
     */
    public const NOT_SENT_YET = ['scheduled_report', 'ticket_resolved'];

    /**
     * before/after: the paragraphs over and under the button. sample: what a preview is filled with;
     * a value with a dot in front is a text key.
     *
     * @var array<string, Template>
     */
    public const ALL = [
        'reset' => ['audience' => 'staff', 'sender' => 'auth', 'before' => ['lead'], 'after' => ['valid', 'ignore'], 'facts' => [], 'sample' => ['minutes' => '60', 'link' => '/reset-password?token=preview']],
        'invitation' => ['audience' => 'staff', 'sender' => 'auth', 'before' => ['lead'], 'after' => ['valid', 'ignore'], 'facts' => [], 'sample' => ['days' => '7', 'link' => '/invitation?token=preview']],
        'new_device' => ['audience' => 'staff', 'sender' => 'auth', 'before' => ['lead'], 'after' => ['not_you', 'manage'], 'facts' => ['device', 'place', 'time', 'ip'], 'sample' => ['device' => '.device', 'place' => '.place', 'time' => '.time', 'ip' => '196.188.0.1', 'link' => '/forgot-password']],
        'staff_notice' => ['audience' => 'staff', 'sender' => 'notifications', 'before' => ['lead'], 'after' => ['why'], 'facts' => [], 'sample' => ['title' => '.title', 'text' => '.text', 'link' => '/inbox']],
        'workspace_alert' => ['audience' => 'staff', 'sender' => 'notifications', 'before' => ['lead'], 'after' => ['why'], 'facts' => [], 'sample' => ['title' => '.title', 'text' => '.text', 'link' => '/admin/settings/quotas']],
        'scheduled_report' => ['audience' => 'staff', 'sender' => 'reports', 'before' => ['lead'], 'after' => ['valid'], 'facts' => [], 'sample' => ['report' => '.report', 'period' => '.period', 'link' => '/reports']],
        'ticket_resolved' => ['audience' => 'customer', 'sender' => 'notifications', 'before' => ['lead', 'rate'], 'after' => [], 'facts' => [], 'sample' => ['ticket' => '#4812', 'link' => '/rate/preview']],
        'transcript' => ['audience' => 'customer', 'sender' => 'notifications', 'before' => ['lead'], 'after' => ['ignore'], 'facts' => [], 'sample' => ['chat' => '.chat']],
    ];

    /** @return Template */
    public static function get(string $key): array
    {
        return self::ALL[$key];
    }

    /** @return list<string> every text key this email needs */
    public static function keys(string $key): array
    {
        $template = self::ALL[$key];
        $keys = ["emails.subject.{$key}", "emails.title.{$key}"];
        foreach ([...$template['before'], ...$template['after']] as $part) {
            $keys[] = "emails.body.{$key}.{$part}";
        }
        if (isset($template['sample']['link'])) {
            array_push($keys, "emails.action.{$key}", 'emails.link_fallback');
        }
        foreach ($template['facts'] as $fact) {
            $keys[] = 'emails.fact.'.$fact;
        }

        return $keys;
    }

    /** @return array<string, mixed> values to look at an email with */
    public static function sample(string $key, string $language): array
    {
        $values = [];
        foreach (self::ALL[$key]['sample'] as $name => $value) {
            $values[$name] = match (true) {
                $value === '.chat' => [
                    ['who' => 'customer', 'text' => (string) __('emails.sample.said_customer', [], $language), 'at' => '07:02'],
                    ['who' => 'team', 'text' => (string) __('emails.sample.said_team', [], $language), 'at' => '07:04'],
                ],
                str_starts_with($value, '.') => (string) __('emails.sample.'.substr($value, 1), [], $language),
                $name === 'link' => url($value),
                default => $value,
            };
        }

        return $values;
    }
}
