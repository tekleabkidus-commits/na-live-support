<?php

declare(strict_types=1);

use App\Domain\Foundation\Tenancy\EmergencyReadOnly;
use App\Domain\Foundation\Tenancy\ReadOnlyDoors;
use App\Models\User;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 01 FS-03 — in emergency read-only mode every staff door that writes is shut. Walked from
| the route list, so a door added next year is in this test on the day it is added.
|--------------------------------------------------------------------------
*/

/** Doors that write and that the mode does NOT touch, by name or address, each with its reason. */
const OUTSIDE_THE_STAFF_SURFACE = [
    // Signing in and out stays possible.
    'auth.login' => 'signing in', 'auth.2fa.challenge' => 'signing in', 'auth.logout' => 'signing out',
    'auth.password.forgot' => 'signing in', 'auth.password.reset' => 'signing in',
    'auth.invitation.accept' => 'signing in for the first time', 'auth.invitation.resend' => 'signing in for the first time',
    // Customers and channels: what comes in is stored and acknowledged (FS-03, Doc 01 FR-05).
    'foundation.webhook.telegram' => 'a channel delivers', 'foundation.webhook.sms_dlr' => 'a channel delivers',
    'foundation.webhook.sms_dlr_signed' => 'a channel delivers', 'foundation.webhook.sms_mo' => 'a channel delivers',
    'auth.widget.session' => 'a visitor', 'auth.widget.broadcast' => 'a visitor', 'csat.widget.submit' => 'a visitor', 'kb.widget.feedback' => 'a visitor',
    'widget.beacon' => 'a visitor', 'widget.context' => 'a visitor', 'widget.forms.steps' => 'a visitor', 'widget.identify' => 'a visitor',
    'widget.media.store' => 'a visitor', 'widget.messages.store' => 'a visitor', 'widget.receipts' => 'a visitor', 'widget.typing' => 'a visitor', 'widget.transcript.email' => 'a visitor',
    // Not a company's doors.
    'broadcasting/auth' => 'opens a live connection, stores nothing',
    'horizon.jobs-batches.retry' => 'the platform owner\'s queue screen', 'horizon.retry-jobs.show' => 'the platform owner\'s queue screen',
    'horizon.monitoring.store' => 'the platform owner\'s queue screen', 'horizon.monitoring-tag.destroy' => 'the platform owner\'s queue screen',
    'storage.local.upload' => 'the framework\'s signed upload to a local disk',
];

/** @return array<string, RoutingRoute> name or address => every route that is not a plain read */
function writeDoors(): array
{
    $doors = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== []) {
            $doors[$route->getName() ?? $route->uri()] = $route;
        }
    }

    return $doors;
}

function readOnlyScene(): array
{
    $tenant = activateTenant(createTenant());
    $user = asTenant($tenant, fn (): User => grantAllPermissions(User::factory()->create()));
    asTenant($tenant, fn (): bool => app(EmergencyReadOnly::class)->switch(true, 'test fixture', 'test fixture'));
    readOnlyFresh();

    return [$tenant, $user];
}

function readOnlyFresh(): void
{
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
}

it('shuts every staff door that writes, and leaves open only what the two lists name', function (): void {
    [, $user] = readOnlyScene();
    $open = [];
    $wrong = [];

    foreach (writeDoors() as $name => $route) {
        if (isset(OUTSIDE_THE_STAFF_SURFACE[$name])) {
            continue;
        }
        readOnlyFresh();
        $address = preg_replace_callback('/\{(\w+)\??\}/', static fn (): string => (string) Str::uuid7(), $route->uri());
        $method = array_values(array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']))[0];
        $answer = test()->actingAs($user, 'staff')->json($method, 'https://localhost/'.$address);

        if ($answer->json('code') === 'emergency_read_only') {
            if ($answer->status() !== 503 || $answer->headers->get(ReadOnlyDoors::HEADER) !== '1' || isset(ReadOnlyDoors::STAY_OPEN[$name])) {
                $wrong[] = $name;
            }
        } else {
            $open[] = $name;
        }
    }

    $allowed = array_keys(ReadOnlyDoors::STAY_OPEN);
    sort($allowed);
    sort($open);
    expect($wrong)->toBe([])->and($open)->toBe($allowed, 'a staff door that writes is open in read-only mode, or the list names one that is not there');
});

it('keeps the list of open staff doors exactly this short', function (): void {
    // One more name here is one more door that writes while somebody looks into a fault: think twice.
    expect(array_keys(ReadOnlyDoors::STAY_OPEN))->toBe([
        'auth.password.change', 'auth.2fa.begin', 'auth.2fa.confirm', 'auth.sessions.revoke', 'auth.sessions.revoke_others', 'inbox.status.heartbeat', 'sms.broadcasts.cancel',
        'ai.backoffice.thresholds.simulate', 'ai.backoffice.thresholds.flips', 'customers.merge.preview', 'sms.gateways.resolve', 'sms.templates.validate',
        'widgets.config.validate', 'workflow.forms.preview', 'workflow.macros.preview', 'workflow.rules.dry_run', 'workflow.sla.example',
        'reports.panel', 'reports.dashboards.preview', 'reports.dashboards.offer', 'reports.dashboards.audience',
    ])->and(ReadOnlyDoors::OPEN_TO_STOP)->toBe(['ai.backoffice.killswitches.flip' => 'off', 'settings.stops.ai' => 'stopped', 'settings.stops.sends' => 'stopped']);
});

it('lets a company stop the AI, a group SMS and everything that leaves, because all of it goes on meanwhile; it starts none of them', function (): void {
    [$tenant, $user] = readOnlyScene();
    $post = function (string $door, array $body = []) use ($user) {
        readOnlyFresh();

        return test()->actingAs($user, 'staff')->postJson('https://localhost'.$door, $body);
    };
    $switch = ['surface' => 'chatbot', 'confirm' => true, 'reason' => 'fixture'];

    $post('/admin/ai/kill-switches/flip', [...$switch, 'off' => true])->assertOk();
    expect(asTenant($tenant, fn (): mixed => DB::table('ai_kill_switches')->where('surface', 'chatbot')->value('is_off')))->toBeTrue();
    $post('/admin/ai/kill-switches/flip', [...$switch, 'off' => false])->assertStatus(503)->assertJsonPath('code', 'emergency_read_only');
    $post('/admin/ai/kill-switches/flip', $switch)->assertStatus(503);
    expect(asTenant($tenant, fn (): mixed => DB::table('ai_kill_switches')->where('surface', 'chatbot')->value('is_off')))->toBeTrue();

    // The same from the page with both stops, and everything that leaves.
    $post('/admin/settings/stops/ai/copilot', ['stopped' => true])->assertOk();
    $post('/admin/settings/stops/ai/copilot', ['stopped' => false])->assertStatus(503);
    $post('/admin/settings/stops/sends', ['stopped' => true])->assertOk();
    $post('/admin/settings/stops/sends', ['stopped' => false])->assertStatus(503);
    expect(asTenant($tenant, fn (): mixed => app(App\Support\Settings\SettingsRepository::class)->get('messaging.hold_all_sends')))->toBeTrue()
        ->and(asTenant($tenant, fn (): mixed => DB::table('ai_kill_switches')->where('surface', 'copilot')->value('is_off')))->toBeTrue();

    // The door is open, and its own rules stand: there is no such group SMS.
    $post('/admin/sms/api/broadcasts/'.Str::uuid7().'/cancel')->assertNotFound();
    $post('/admin/sms/api/broadcasts/'.Str::uuid7().'/launch')->assertStatus(503);
});

it('names no door outside the staff surface that carries the staff guard, or that is gone', function (): void {
    $doors = writeDoors();

    foreach (array_keys(OUTSIDE_THE_STAFF_SURFACE) as $name) {
        expect($doors)->toHaveKey($name);
        $guards = implode(' ', array_filter($doors[$name]->gatherMiddleware(), is_string(...)));
        expect($guards)->not->toContain('tenant.state:staff')->not->toContain('permission:');
    }
});

it('says it in the reader\'s words, and still lets them read', function (): void {
    [$tenant, $user] = readOnlyScene();
    asTenant($tenant, fn () => $user->forceFill(['locale' => 'am'])->save());
    $as = function () use ($user) {
        readOnlyFresh();

        return test()->actingAs($user, 'staff');
    };

    // A page's own door and one of the staff API, which learns the reader's language at different moments.
    foreach (['/inbox/notifications/read-all', '/api/staff/admin/users'] as $door) {
        app()->setLocale('en');
        $as()->postJson('https://localhost'.$door)->assertStatus(503)
            ->assertJsonPath('detail', __('foundation.read_only.refused', [], 'am'))
            ->assertJsonPath('title', __('foundation.error.emergency_read_only', [], 'am'))
            ->assertHeader('Content-Type', 'application/problem+json');
    }
    $as()->getJson('https://localhost/inbox/list?view=unassigned')->assertOk()->assertHeader(ReadOnlyDoors::HEADER, '1');

    foreach (['/admin/staff', '/security'] as $page) {
        $standing = $as()->get('https://localhost'.$page)->assertOk()->viewData('page')['props']['standing'];
        expect($standing['read_only'])->toBeTrue()->and($standing['read_only_text'])->toBe(__('foundation.read_only.banner', [], 'am'));
    }

    asTenant($tenant, fn (): bool => app(EmergencyReadOnly::class)->switch(false, 'solved', 'test fixture'));
    $as()->getJson('https://localhost/inbox/list?view=unassigned')->assertOk()->assertHeader(ReadOnlyDoors::HEADER, '0');
    $as()->postJson('https://localhost/inbox/notifications/read-all')->assertOk();
});
