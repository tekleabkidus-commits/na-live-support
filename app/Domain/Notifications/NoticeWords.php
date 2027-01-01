<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Domain\Settings\CompanyName;
use App\Support\Settings\LocalTime;
use App\Support\Values\Scalar;
use Carbon\CarbonImmutable;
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
    public function __construct(private readonly CompanyName $company, private readonly LocalTime $time) {}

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
            'queue' => $name('queues', $facts['queue'] ?? null),
            'gateway' => $name('sms_gateways', $facts['gateway_id'] ?? null),
            'bot' => $name('telegram_bots', $facts['bot_id'] ?? null, 'username'),
            'account' => isset($facts['connection_id']) ? Scalar::text(DB::table('telegram_business_connections')->where('connection_id', Scalar::text($facts['connection_id']))->orderByDesc('created_at')->value('account_name')) : '',
            'rule' => $name('automation_rules', $facts['rule_id'] ?? null),
            'quota' => $quota === '' ? '' : (string) __('settings.quota.'.$quota, [], $language),
            'purpose' => isset($facts['purpose']) ? (string) __('notifications.purpose.'.Scalar::text($facts['purpose']), [], $language) : '',
            'domain' => Scalar::text($facts['domain'] ?? ''),
            'email' => isset($facts['template']) ? (string) __('emails.name.'.Scalar::text($facts['template']), [], $language) : '',
            'note' => Scalar::text($facts['note'] ?? ''),
            ...$this->report($facts, $language),
            'count' => Scalar::text($facts['count'] ?? ''), 'ok' => Scalar::text($facts['ok'] ?? ''), 'failed' => Scalar::text($facts['failed'] ?? ''),
            'percent' => Scalar::text($facts['percent'] ?? ''), 'spend' => Scalar::text($facts['spend'] ?? ''), 'threshold' => Scalar::text($facts['threshold'] ?? ''), 'currency' => Scalar::text($facts['currency'] ?? ''),
        ];
    }

    /**
     * Doc 15 FR-16/FR-17: the schedule or the file it is about, and how long the file is there.
     *
     * @param  array<string, mixed>  $facts
     * @return array{report: string, until: string}
     */
    private function report(array $facts, string $language): array
    {
        $id = static fn (string $key): ?string => is_string($facts[$key] ?? null) && Str::isUuid($facts[$key]) ? $facts[$key] : null;
        $file = $id('export_id') === null ? null : DB::table('report_exports')->where('id', $id('export_id'))->first(['file_name', 'reference', 'expires_at']);
        $name = $id('schedule_id') === null ? null : DB::table('report_schedules')->where('id', $id('schedule_id'))->value('name');

        return [
            'report' => Scalar::text($name ?? $file->file_name ?? $file->reference ?? ''),
            'until' => $file?->expires_at === null ? '' : (string) __('notifications.file_until', [
                'day' => CarbonImmutable::parse(Scalar::text($file->expires_at), 'UTC')->setTimezone($this->time->zone())->format('Y-m-d'),
            ], $language),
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
            $category === 'notify.reports.schedule_stopped' => '/reports/schedules?schedule='.Scalar::text($facts['schedule_id'] ?? ''),
            str_starts_with($category, 'notify.reports.') => '/reports/exports?file='.Scalar::text($facts['export_id'] ?? ''),
            $category === 'notify.automation.problem' => '/admin/workflow/rules',
            str_starts_with($category, 'notify.routing.') && $category !== 'notify.routing.broadcast' => '/admin/organization',
            default => '/inbox',
        };
    }
}
