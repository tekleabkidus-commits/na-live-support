<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Domain\Settings\CompanyName;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * A notice in words, and where it leads (Doc 16 FR-09; Doc 07 SEC-04). It is made from what is true
 * when it is read: the row holds only ids. Nothing a customer wrote and no customer's name is ever
 * in it, because an email waits in places this platform does not guard.
 */
final class NoticeWords
{
    public function __construct(private readonly CompanyName $company) {}

    /**
     * @param  array<string, mixed>  $facts
     * @return array{title: string, text: string, href: string}
     */
    public function of(string $category, array $facts, ?string $ticketId, string $language): array
    {
        $kind = Scalar::text($facts['kind'] ?? '');
        $name = str_replace('.', '_', Str::after($category, 'notify.'));
        $key = $kind !== '' && Lang::has("notifications.say.{$name}_{$kind}", 'en') ? "{$name}_{$kind}" : $name;
        $vars = $this->vars($facts, $ticketId, $language);
        $say = static fn (string $part): string => Lang::has("notifications.say.{$key}.{$part}", 'en') ? (string) __("notifications.say.{$key}.{$part}", $vars, $language) : '';
        $title = $say('title') ?: (string) __('notifications.say.other', $vars, $language);

        return ['title' => $title, 'text' => $say('text'), 'href' => $this->href($category, $facts, $ticketId)];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, string>
     */
    private function vars(array $facts, ?string $ticketId, string $language): array
    {
        $number = $ticketId === null ? null : DB::table('tickets')->where('id', $ticketId)->value('number');
        $name = static fn (string $table, mixed $id, string $column = 'name'): string => is_string($id) && Str::isUuid($id) ? Scalar::text(DB::table($table)->where('id', $id)->value($column)) : '';
        $quota = Scalar::text($facts['quota'] ?? '');

        return [
            'company' => $this->company->now(),
            'ticket' => $number === null ? '' : '#'.Scalar::text($number),
            'person' => $name('users', $facts['person_id'] ?? null),
            'queue' => $name('queues', $facts['queue_id'] ?? null),
            'gateway' => $name('sms_gateways', $facts['gateway_id'] ?? null),
            'bot' => $name('telegram_bots', $facts['bot_id'] ?? null, 'username'),
            'account' => isset($facts['connection_id']) ? Scalar::text(DB::table('telegram_business_connections')->where('connection_id', Scalar::text($facts['connection_id']))->orderByDesc('created_at')->value('account_name')) : '',
            'rule' => $name('automation_rules', $facts['rule_id'] ?? null),
            'quota' => $quota === '' ? '' : (string) __('settings.quota.'.$quota, [], $language),
            'purpose' => isset($facts['purpose']) ? (string) __('notifications.purpose.'.Scalar::text($facts['purpose']), [], $language) : '',
            'domain' => Scalar::text($facts['domain'] ?? ''),
            'email' => isset($facts['template']) ? (string) __('emails.name.'.Scalar::text($facts['template']), [], $language) : '',
            'note' => Scalar::text($facts['note'] ?? ''),
            'count' => Scalar::text($facts['count'] ?? ''), 'ok' => Scalar::text($facts['ok'] ?? ''), 'failed' => Scalar::text($facts['failed'] ?? ''),
            'percent' => Scalar::text($facts['percent'] ?? ''), 'spend' => Scalar::text($facts['spend'] ?? ''), 'threshold' => Scalar::text($facts['threshold'] ?? ''), 'currency' => Scalar::text($facts['currency'] ?? ''),
        ];
    }

    /** @param array<string, mixed> $facts */
    private function href(string $category, array $facts, ?string $ticketId): string
    {
        if ($ticketId !== null) {
            return '/inbox/t/'.$ticketId;
        }

        return match (true) {
            str_starts_with($category, 'notify.telegram.') => '/admin/telegram/bots',
            $category === 'notify.sms.broadcast_finished' => '/admin/sms/broadcasts',
            str_starts_with($category, 'notify.sms.') => '/admin/sms/gateways',
            $category === 'notify.ai.killswitch_changed' => '/admin/settings/stops',
            $category === 'notify.ai.quota_80', $category === 'notify.workspace.quota' => '/admin/settings/quotas',
            str_starts_with($category, 'notify.kb.') => '/admin/kb',
            $category === 'notify.workspace.sender' => '/admin/settings/branding/senders',
            $category === 'notify.workspace.email_plain' => '/admin/settings/branding/emails',
            $category === 'notify.workspace.approval' => Scalar::text($facts['href'] ?? '/admin/settings'),
            $category === 'notify.automation.problem' => '/admin/workflow/rules',
            str_starts_with($category, 'notify.routing.') && $category !== 'notify.routing.broadcast' => '/admin/organization',
            default => '/inbox',
        };
    }
}
