<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Domain\Sms\Catalog\SendableEvent;
use App\Domain\Sms\Gateways\GatewayAvailability;
use App\Domain\Sms\Pipeline\EnqueueResult;
use App\Domain\Sms\Pipeline\EnqueueSms;
use App\Domain\Sms\Pipeline\SendRequest;
use App\Support\Flags\FeatureRegistry;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;

/**
 * An SMS to a colleague (Doc 16 FR-09, Doc 14 FR-01). It goes through the one door every SMS goes
 * through, with its guards, its limits and its log, and as the event that door has for the team. The
 * words are the company's own template: that something waits in the app, never what. No name, no
 * number of a ticket, nothing about a customer (Doc 07 SEC-04).
 */
final class StaffSms
{
    public function __construct(
        private readonly EnqueueSms $enqueue,
        private readonly GatewayAvailability $gateways,
        private readonly FeatureRegistry $features,
        private readonly SettingsRepository $settings,
    ) {}

    /** @return 'module'|'gateway'|null why this company can send none at all */
    public function problem(): ?string
    {
        return match (true) {
            ! $this->features->active('sms.enabled'), $this->settings->get('sms.events.'.SendableEvent::SecurityNotification->value.'.enabled') !== true => 'module',
            ! $this->gateways->exists() => 'gateway',
            default => null,
        };
    }

    public function send(string $phone, string $language, string $causationId): EnqueueResult
    {
        $request = new SendRequest(SendableEvent::SecurityNotification, customerId: null, phoneE164Override: $phone, language: $language);

        return DB::transaction(fn (): EnqueueResult => $this->enqueue->enqueue($request, $causationId));
    }
}
