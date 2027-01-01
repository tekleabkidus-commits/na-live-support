<?php

declare(strict_types=1);

use App\Domain\Auth\Password\InvitationIssuer;
use App\Domain\Branding\GuestBrand;
use App\Domain\Branding\PageLook;
use App\Domain\Branding\ThemeStore;
use App\Models\User;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/BrandingSupport.php';

/* Doc 16 FR-01, FR-03, FS-01, EC-01, NFR-01; Doc 02 SEC-01: whose look a page has, and who may see which. */

/** @param array<string, mixed> $changes */
function brandLive(User $admin, array $changes): void
{
    brandSave($admin, $changes)->assertOk();
    brandPublish($admin)->assertOk();
}

it('draws the pages of a company in its look, and the editor in the look of the platform', function (): void {
    [, $admin] = brandScene();
    brandLive($admin, ['product_name' => 'Selam Support', 'colors.primary' => '#2f5ac8']);
    settingsPage($admin, '/general')->assertOk()->assertSee('--ds-accent:#2f5ac8', false)->assertSee('<title inertia>Selam Support</title>', false);
    settingsPage($admin, '/branding')->assertOk()->assertDontSee('--ds-accent:#2f5ac8;', false);
});

it('shows a stranger the look of the company this browser last signed in to, and nothing else about it', function (): void {
    [$tenant, $admin] = brandScene();
    brandLive($admin, ['product_name' => 'Selam Support']);
    settingsPage($admin, '/general')->assertCookie(GuestBrand::COOKIE, $tenant->identifier());

    auth('staff')->logout();
    app(App\Support\Tenancy\TenantContext::class)->clear();
    $door = $this->withCookie(GuestBrand::COOKIE, $tenant->identifier())->get('https://localhost/login')->assertOk()->assertSee('Selam Support');
    expect($door->getContent())->not->toContain($tenant->identifier())->not->toContain('"away":{');
    // A cookie somebody wrote by hand is not one of ours.
    $this->flushSession();
    $this->withUnencryptedCookie(GuestBrand::COOKIE, $tenant->identifier())->get('https://localhost/login')->assertOk();
});

it('shows the draft to the session that asked for it and to nobody else', function (): void {
    [, $admin] = brandScene();
    $colleague = settingsPerson(['settings.view', 'branding.edit'], 'Colleague Role');
    brandSave($admin, ['product_name' => 'Selam Draft', 'colors.primary' => '#7a1fa2'])->assertOk();
    $draft = fn (User $who, bool $asked): Illuminate\Testing\TestResponse => tap($this->actingAs($who, 'staff')->withSession([PageLook::PREVIEW => $asked ? 'a-mark' : null])->get('https://localhost/admin/settings/general'), static fn () => bindTenant($GLOBALS['__settings_tenant']));

    $draft($admin, true)->assertOk()->assertSee('data-testid="preview-banner"', false)->assertSee('--ds-accent:#7a1fa2', false);
    $draft($admin, false)->assertDontSee('preview-banner', false)->assertDontSee('#7a1fa2', false);
    // The mark alone is not enough: without the right it does nothing.
    $reader = settingsPerson(['settings.view'], 'Reader Role');
    $draft($reader, true)->assertDontSee('preview-banner', false)->assertDontSee('#7a1fa2', false);
    settingsApi($colleague, 'POST', '/branding/preview')->assertOk()->assertSessionHas(PageLook::PREVIEW);
    $mark = session(PageLook::PREVIEW);
    settingsPage($colleague, '/general')->assertSee('preview-banner', false);
    test()->actingAs($colleague, 'staff')->post('https://localhost/admin/settings/branding/preview/exit')->assertRedirect('/admin/settings/branding')->assertSessionMissing(PageLook::PREVIEW);
    bindTenant($GLOBALS['__settings_tenant']);
    // An answer that was on its way writes the old session back: the preview stays over.
    test()->withSession([PageLook::PREVIEW => $mark]);
    settingsPage($colleague, '/general')->assertDontSee('preview-banner', false)->assertSessionMissing(PageLook::PREVIEW);
});

it('tells an open page about a new look, and says little when there is none', function (): void {
    [, $admin] = brandScene();
    brandLive($admin, ['colors.primary' => '#2f5ac8']);
    $ask = fn (string $version): Illuminate\Testing\TestResponse => tap($this->actingAs($admin, 'staff')->getJson('https://localhost/brand/now?version='.$version), static fn () => bindTenant($GLOBALS['__settings_tenant']));
    $ask('2')->assertOk()->assertExactJson(['version' => 2]);
    $ask('1')->assertOk()->assertJsonPath('version', 2)->assertJsonPath('css', fn (string $css): bool => str_contains($css, '#2f5ac8'));
});

it('keeps working on the last look when its table does not answer, and tells the admins alone', function (): void {
    [, $admin] = brandScene();
    $agent = settingsPerson(['settings.view'], 'Reader Role');
    brandLive($admin, ['product_name' => 'Selam Support']);
    settingsPage($admin, '/general')->assertOk();

    // The copies that are not the last one are gone, and the table refuses.
    app(ThemeStore::class)->forget();
    DB::connection()->beforeExecuting(static function (string $query): void {
        if (str_contains($query, 'from "theme_versions"')) {
            throw new RuntimeException('the table is away');
        }
    });
    settingsPage($admin, '/general')->assertOk()->assertSee('<title inertia>Selam Support</title>', false)->assertSee('"away":', false);
    $seen = settingsPage($admin, '/general')->viewData('page');
    expect(data_get($seen, 'props.brand.away'))->not->toBeNull();
    app(ThemeStore::class)->forget();
    expect(data_get(settingsPage($agent, '/general')->viewData('page'), 'props.brand.away'))->toBeNull();
});

it('leaves the look of one company out of the pages of another', function (): void {
    [, $admin] = brandScene();
    brandLive($admin, ['product_name' => 'Selam Support', 'colors.primary' => '#2f5ac8']);
    [, $other] = brandScene();
    settingsPage($other, '/general')->assertOk()->assertDontSee('Selam Support')->assertDontSee('#2f5ac8', false);
    settingsApi($other, 'GET', '/branding/versions/2')->assertNotFound();
});

it('draws an invitation in the look of the company that invites', function (): void {
    [, $admin] = brandScene();
    brandLive($admin, ['product_name' => 'Selam Support']);
    Illuminate\Support\Facades\Mail::fake();
    $invited = User::factory()->create();
    app(InvitationIssuer::class)->issue($invited, Carbon\CarbonImmutable::now(), request(), $admin->identifier());
    $html = '';
    Illuminate\Support\Facades\Mail::assertQueued(App\Mail\InvitationMail::class, function (App\Mail\InvitationMail $mail) use (&$html): bool {
        $html = (string) $mail->email?->html;

        return true;
    });
    preg_match('/invitation\?token=([^"&<]+)/', $html, $token);
    expect($html)->toContain('Selam Support')->and($token)->toHaveCount(2);

    auth('staff')->logout();
    app(App\Support\Tenancy\TenantContext::class)->clear();
    $this->get('https://localhost/invitation?token='.$token[1])->assertOk()->assertSee('<title inertia>Selam Support</title>', false);
});
