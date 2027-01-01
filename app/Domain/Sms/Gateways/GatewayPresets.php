<?php

declare(strict_types=1);

namespace App\Domain\Sms\Gateways;

/**
 * Doc 14 FR-07 / T-02 — mappings an admin can start from, so that a known vendor needs no technical field (R-D14-1.2:
 * GeezSMS is a mapping, not a driver). What the vendor notes do not settle stays empty for the admin: the price, the
 * sender. The credential is never part of a mapping (SEC-01).
 */
final class GatewayPresets
{
    /** @return array<string, array{name: string, config: array<string, mixed>}> */
    public static function all(): array
    {
        $geez = FixtureGatewaySeeder::geezsmsMapping('https://api.geezsms.com/api/v1'); // vendor notes §1
        $geez['rate_card'] = [];

        return [
            'geezsms' => ['name' => 'GeezSMS', 'config' => $geez],
        ];
    }
}
