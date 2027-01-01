<?php

declare(strict_types=1);

namespace App\Domain\Auth\Devices;

use App\Domain\Branding\Emails\Emails;
use App\Mail\WrittenMail;
use App\Models\Device;
use App\Models\User;
use App\Support\Settings\LocalTime;
use App\Support\Settings\SettingsRepository;
use App\Support\Values\Scalar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * "New sign-in from a device we do not recognize" (Doc 02 T-03; the email of B7-S09 I04). Sent once
 * for a device, and not for the first one a person ever uses: that one is new to everybody. It is
 * about the safety of the account, so no preference can turn it off, and it never holds up a sign-in.
 */
final class NewDeviceNotice
{
    public function __construct(
        private readonly Emails $emails,
        private readonly SettingsRepository $settings,
        private readonly LocalTime $time,
    ) {}

    public function tell(User $user, Device $device, Request $request): void
    {
        try {
            if (! DB::table('devices')->where('user_id', $user->identifier())->where('id', '<>', $device->identifier())->exists()) {
                return;
            }
            $address = Scalar::text($user->getAttribute('email'));
            $told = DB::table('devices')->where('id', $device->identifier())->whereNull('notified_at')->update(['notified_at' => DB::raw('clock_timestamp()')]);
            if ($address === '' || $told !== 1) {
                return;
            }
            $language = Scalar::text($user->getAttribute('locale')) ?: (Scalar::text($this->settings->get('tenant.default_language')) ?: 'en');
            $place = implode(', ', array_filter([Scalar::text($device->last_city), Scalar::text($device->last_country_code)]));
            Mail::to($address)->send((new WrittenMail($this->emails->make('new_device', $language, [
                'device' => Scalar::text($device->label), 'place' => $place, 'time' => $this->time->stamp(now()->getTimestamp()), 'ip' => (string) $request->ip(), 'link' => url('/forgot-password'),
            ])))->locale($language));
        } catch (Throwable $e) {
            Log::error('the notice about a new device could not be sent', ['metric' => 'auth.new_device_notice_failed', 'exception' => $e::class]);
        }
    }
}
