<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Domain\Branding\Emails\Emails;
use App\Domain\Notifications\Choices;
use App\Domain\Notifications\Families;
use App\Domain\Notifications\NoticeWords;
use App\Domain\Notifications\StaffSms;
use App\Mail\WrittenMail;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantAware;
use App\Support\Values\Scalar;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * One notice by email or SMS (Doc 16 FR-09). The row says what has to go out; whoever takes it from
 * "waiting" sends it, so a job that runs twice sends once. Whether the person still wants it, is
 * still here and can still be reached is asked again now.
 */
final class SendNotice implements ShouldQueue
{
    use Queueable, TenantAware;

    public int $tries = 3;

    public function __construct(public readonly string $deliveryId)
    {
        $this->captureTenant();
        $this->onQueue('mail');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 300];
    }

    public function handle(Choices $choices, NoticeWords $words, Emails $emails, StaffSms $sms, SettingsRepository $settings): void
    {
        /** @var object{user_id: string, category: string, family: string, channel: string, event_id: string, payload: string}|null $row */
        $row = DB::table('notification_deliveries')->where('id', $this->deliveryId)->where('state', 'waiting')->first(['user_id', 'category', 'family', 'channel', 'event_id', 'payload']);
        $user = $row === null ? null : User::query()->whereNull('disabled_at')->find($row->user_id);
        if ($row === null) {
            return;
        }
        if ($user === null) {
            $this->close('skipped', 'account_off');

            return;
        }
        $cell = $choices->now($row->user_id, $row->family)[$row->channel];
        if (! $cell['on'] || $cell['quiet']) {
            $this->close('skipped', $cell['quiet'] ? 'muted' : 'not_wanted');

            return;
        }
        $language = Scalar::text($user->getAttribute('locale')) ?: (Scalar::text($settings->get('tenant.default_language')) ?: 'en');

        if ($row->channel === 'sms') {
            // The door itself keeps an SMS from going out twice for one event, and says why one does not go out at all.
            $phone = $choices->profile($row->user_id)['phone'];
            $result = $phone === null ? null : $sms->send($phone, $language, $row->event_id);
            $this->close(in_array($result?->status, ['queued', 'held'], true) ? 'sent' : 'skipped', $result === null ? 'phone' : $result->reason);

            return;
        }

        /** @var array<string, mixed> $facts */
        $facts = (array) json_decode($row->payload, true, 8, JSON_THROW_ON_ERROR);
        $ticket = is_string($facts['ticket_id'] ?? null) ? $facts['ticket_id'] : null;
        $said = $words->of($row->category, $facts, $ticket, $language);
        $email = $emails->make(Families::all()[$row->family]['template'] ?? 'staff_notice', $language, ['title' => $said['title'], 'text' => $said['text'], 'link' => url($said['href'])]);
        if ($this->close('sent')) {
            Mail::to(Scalar::text($user->getAttribute('email')))->send((new WrittenMail($email))->locale($language));
        }
    }

    public function failed(?Throwable $e): void
    {
        $this->close('failed', $e === null ? null : class_basename($e));
    }

    /** @return bool was it this job that took it? */
    private function close(string $state, ?string $reason = null): bool
    {
        return DB::table('notification_deliveries')->where('id', $this->deliveryId)->where('state', 'waiting')
            ->update(['state' => $state, 'reason' => $reason, 'sent_at' => $state === 'sent' ? DB::raw('clock_timestamp()') : null]) === 1;
    }
}
