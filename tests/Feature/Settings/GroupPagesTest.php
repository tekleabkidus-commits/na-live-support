<?php

declare(strict_types=1);

use App\Domain\Branding\ThemeStore;
use App\Support\Quota\Quota;
use App\Support\Quota\QuotaMeter;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/SettingsSupport.php';

/* Doc 16 FR-08, UX-08 and B6-S11: what a group page says beside its rows. */

/** @return array<string, mixed> */
function groupProps(App\Models\User $user, string $group): array
{
    return settingsPage($user, '/'.$group)->assertOk()->viewData('page')['props'];
}

it('J17: a new company reads what is left to do, each step leaves when it is done, and then the list goes', function (): void {
    [, $user] = settingsScene(['settings.view', 'settings.edit', 'branding.edit', 'telegram.bots.manage', 'staff.view']);
    $steps = static fn (): ?array => ($start = groupProps($user, 'general')['start']) === null ? null : array_column($start, 'done', 'key');
    expect($steps())->toBe(['place' => false, 'bot' => false, 'team' => false, 'look' => false]);

    settingsApi($user, 'PUT', '/values', ['changes' => [['key' => 'tenant.company_name', 'value' => 'Selam Bet', 'version' => 0]]])->assertOk();
    settingsPerson(['tickets.view'], 'Agent Role');
    expect($steps())->toBe(['place' => true, 'bot' => false, 'team' => true, 'look' => false]);
    DB::table('telegram_bots')->insert(['id' => (string) Illuminate\Support\Str::uuid7(), 'tenant_id' => $GLOBALS['__settings_tenant']->identifier(), 'telegram_bot_id' => 7000000002, 'username' => 'start_bot', 'display_name' => 'Start', 'mode' => 'direct', 'status' => 'active']);
    $live = app(ThemeStore::class)->live()['payload'];
    DB::table('theme_versions')->insert(['id' => (string) Illuminate\Support\Str::uuid7(), 'tenant_id' => $GLOBALS['__settings_tenant']->identifier(), 'version' => 2, 'kind' => 'publish', 'payload' => json_encode($live), 'changes' => '[]', 'published_by' => $user->identifier()]);
    app(ThemeStore::class)->forget();
    expect($steps())->toBeNull();
});

it('J15: the bars of what the plan allows carry the mark, and say past it and full in words', function (): void {
    [, $user] = settingsScene();
    $limit = app(QuotaMeter::class)->headroom(Quota::AiTokensPerDay)['limit'];
    $bar = static fn (): array => collect(groupProps($user, 'quotas')['quotas']['bars'])->firstWhere('key', 'ai_tokens_per_day');
    expect(groupProps($user, 'quotas')['quotas']['mark'])->toBe(80)->and($bar()['state'])->toBe('fine');
    app(QuotaMeter::class)->allow(Quota::AiTokensPerDay, (int) ceil($limit * 0.85));
    bindTenant($GLOBALS['__settings_tenant']);
    expect($bar()['state'])->toBe('past')->and($bar()['percent'])->toBeGreaterThanOrEqual(85.0)->and($bar()['said'])->toContain(number_format($limit));
});

it('J10, J13, H-03, H-04: the ways to other pages, the legal hold, and the protection that is always on', function (): void {
    [, $user] = settingsScene(['settings.view', 'settings.edit', 'sla.policies.view', 'automation.rules.view', 'csat.view', 'org.departments.view', 'sla.policies.edit', 'automation.rules.edit']);
    $rows = static fn (string $group): array => collect(groupProps($user, $group)['page']['rows'])->keyBy('key')->all();
    expect(array_column(groupProps($user, 'tickets')['page']['links'], 'href'))->toContain('/admin/workflow/sla');
    $files = $rows('files');
    expect($files['media.max_mb']['label'])->toBeString();
    foreach (['retention.messages.months', 'retention.media.months', 'retention.revisions.months'] as $key) {
        expect($files[$key]['help'].$files[$key]['note'])->toContain('legal hold');
    }
    $cap = $rows('routing')['routing.starvation.minutes'];
    expect($cap['note'])->toBe(__('settings.note.always_on'))->and($cap['help'])->toContain('always on');
    // FR-08: the AI group carries its quota; the bar stands under Quotas.
    expect($rows('ai'))->toHaveKey('quota.ai_tokens_per_day')->and($rows('quotas'))->toHaveKey('quota.ai_tokens_per_day');
});

it('H-05: the reply window is edited on its own page with the same rows, and through the same door', function (): void {
    [, $user] = settingsScene(['settings.view', 'settings.edit', 'telegram.bots.manage']);
    $page = static function () use ($user): array {
        $response = test()->actingAs($user, 'staff')->get('https://localhost/admin/telegram/reply-window')->assertOk();
        bindTenant($GLOBALS['__settings_tenant']);

        return collect($response->viewData('page')['props']['rows'])->keyBy('key')->all();
    };
    expect($page())->toHaveKeys(['telegram.business.window_hours', 'telegram.window.closing_hours', 'telegram.window.closing_notify'])
        ->and($page()['telegram.business.window_hours']['floor'])->toBeString()->and($page()['telegram.window.closing_hours']['editable'])->toBeFalse();
    settingsApi($user, 'PUT', '/values', ['changes' => [['key' => 'telegram.business.window_hours', 'value' => 20, 'version' => 0]]])->assertOk();
    expect($page()['telegram.business.window_hours'])->toMatchArray(['value' => 20, 'modified' => true])->and($page()['telegram.business.window_hours']['provenance'])->toBeString();
});

it('FR-07, N11: the default language is changed on the page of the languages', function (): void {
    [, $user] = settingsScene();
    $row = settingsPage($user, '/languages')->assertOk()->viewData('page')['props']['row'][0];
    expect($row['key'])->toBe('tenant.default_language')->and($row['counts'])->toBeTrue()->and($row['editable'])->toBeTrue();
});
