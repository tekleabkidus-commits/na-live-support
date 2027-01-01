<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Domain\Notifications\Choices;
use App\Domain\Notifications\Ways\Way;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantAware;
use App\Support\Values\Scalar;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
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

    public function handle(Choices $choices, SettingsRepository $settings): void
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

        app(Way::ALL[$row->channel])->carry($row, $user, $language, $this->close(...));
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
