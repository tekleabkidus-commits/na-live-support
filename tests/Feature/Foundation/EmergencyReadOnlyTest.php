<?php

declare(strict_types=1);

use App\Domain\Foundation\Tenancy\EmergencyReadOnly;
use App\Models\Tenant;
use App\Support\Flags\FeatureRegistry;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Doc 01 FS-03 — the switch itself: who moves it, what it writes down, what goes on while it is on.
| The doors are tests/Security/ReadOnlySweepTest.
|--------------------------------------------------------------------------
*/

/** @param array<string, mixed> $options @return array{int, string} */
function runReadOnly(array $options): array
{
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
    $exit = Artisan::call('tenant:read-only', ['--no-interaction' => true, ...$options]);

    return [$exit, Artisan::output()];
}

function readOnlyIsOn(Tenant $tenant): bool
{
    return app(EmergencyReadOnly::class)->isOnFor($tenant->identifier());
}

it('turns it on and off for one company, writes it down, and the registered flag says the same', function (): void {
    [$one, $other] = [activateTenant(createTenant()), activateTenant(createTenant())];
    commitFixtures();

    try {
        [$exit, $output] = runReadOnly(['switch' => 'on', 'company' => $one->getAttribute('slug'), '--reason' => 'Looking into a fault', '--by' => 'Fixture Owner']);
        expect($exit)->toBe(0, $output)->and(readOnlyIsOn($one))->toBeTrue()->and(readOnlyIsOn($other))->toBeFalse();
        expect(asTenant($one, fn (): bool => app(FeatureRegistry::class)->active(EmergencyReadOnly::FLAG)))->toBeTrue()
            ->and(asTenant($other, fn (): bool => app(FeatureRegistry::class)->active(EmergencyReadOnly::FLAG)))->toBeFalse();

        // Twice is once, and the first time stands.
        $since = fn (): mixed => asTenant($one, fn () => DB::table('tenants')->where('id', $one->identifier())->value('read_only_since'));
        $first = $since();
        expect(runReadOnly(['switch' => 'on', 'company' => $one->identifier(), '--reason' => 'again'])[0])->toBe(0)->and($since())->toBe($first);

        expect(runReadOnly(['switch' => 'off', 'company' => $one->getAttribute('slug'), '--reason' => 'Solved'])[0])->toBe(0)->and(readOnlyIsOn($one))->toBeFalse();

        $audit = asTenant($one, fn (): array => DB::table('audit_log')->where('action_key', 'tenant.read_only_changed')->orderBy('created_at')->orderBy('id')->get(['actor_type', 'actor_label', 'payload'])->all());
        expect($audit)->toHaveCount(2)
            ->and($audit[0]->actor_label)->toBe('Fixture Owner')->and($audit[0]->actor_type)->toBe('platform_admin')
            ->and(json_decode($audit[0]->payload, true))->toMatchArray(['old' => false, 'new' => true, 'reason' => 'Looking into a fault'])
            ->and(json_decode($audit[1]->payload, true))->toMatchArray(['old' => true, 'new' => false]);
    } finally {
        cleanupTenants([$one->identifier(), $other->identifier()]);
    }
});

it('turns it on for every company at once', function (): void {
    $companies = [activateTenant(createTenant()), activateTenant(createTenant()), createTenant()];
    commitFixtures();

    try {
        runReadOnly(['switch' => 'on', '--all' => true, '--reason' => 'x']);
        expect(array_map(readOnlyIsOn(...), $companies))->toBe([true, true, true]);
        runReadOnly(['switch' => 'off', '--all' => true, '--reason' => 'x']);
        expect(array_map(readOnlyIsOn(...), $companies))->toBe([false, false, false]);
    } finally {
        cleanupTenants(array_map(static fn (Tenant $tenant): string => $tenant->identifier(), $companies));
    }
});

it('does nothing when it is not clear what is meant', function (array $options): void {
    expect(runReadOnly($options)[0])->toBe(1);
})->with([
    'neither a company nor --all' => [['switch' => 'on', '--reason' => 'x']],
    'both' => [['switch' => 'on', 'company' => 'some-company', '--all' => true, '--reason' => 'x']],
    'a word that is no position' => [['switch' => 'maybe', '--all' => true, '--reason' => 'x']],
    'an unknown company' => [['switch' => 'on', 'company' => 'no-such-company', '--reason' => 'x']],
]);

it('cannot be moved by any other code: the database refuses', function (): void {
    $tenant = createTenant();
    bindTenant($tenant);

    expect(fn () => DB::transaction(fn () => DB::table('tenants')->where('id', $tenant->identifier())->update(['read_only_since' => DB::raw('now()')])))
        ->toThrow(Illuminate\Database\QueryException::class, 'emergency switch');
});

it('goes on taking in what a channel delivers and what a visitor writes', function (): void {
    [$bot, $key, $keyId] = webhookFixture('telegram_bot', ['header_secret_hash' => hash('sha256', 'fixture-secret')]);
    asTenant($bot, fn () => App\Models\TelegramBot::query()->create([
        'telegram_bot_id' => 8_144_038_607, 'username' => 'fixture_read_only_bot', 'display_name' => 'Fixture', 'mode' => 'direct', 'key_id' => $keyId,
    ]));
    asTenant($bot, fn (): bool => app(EmergencyReadOnly::class)->switch(true, 'test fixture', 'test fixture'));
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();

    test()->withHeaders(['Authorization' => 'Bearer '.$key, 'X-Telegram-Bot-Api-Secret-Token' => 'fixture-secret'])
        ->postJson('https://localhost/api/webhooks/telegram', ['update_id' => 1, 'message' => [
            'message_id' => 10, 'date' => 1_790_000_000, 'text' => 'Is anybody there?',
            'chat' => ['id' => 777_001, 'type' => 'private'], 'from' => ['id' => 777_001, 'is_bot' => false, 'first_name' => 'Fixture'],
        ]])->assertStatus(202);
    expect(asTenant($bot, fn (): array => DB::table('messages')->pluck('body')->all()))->toBe(['Is anybody there?']);

    [$company, , $widgetKey] = widgetFixture();
    asTenant($company, fn (): bool => app(EmergencyReadOnly::class)->switch(true, 'test fixture', 'test fixture'));
    resetWidgetClient();
    widgetSession($widgetKey)->assertStatus(201);
});
