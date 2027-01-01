<?php

declare(strict_types=1);

use App\Domain\Branding\GuestBrand;
use App\Domain\Branding\ThemeTokens;
use App\Mail\WrittenMail;
use App\Models\Conversation;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use App\Support\Theme\ContrastValidator;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/BrandingSupport.php';

/* Doc 16 FR-01, FR-02, T-02: the look of a company where there is no staff page: website chat, chat by email, paper, error pages. */

/** Publishes a look for the company that is bound. @param array<string, mixed> $changes */
function brandHere(App\Models\Tenant $tenant, array $changes): User
{
    bindTenant($tenant);
    $GLOBALS['__settings_tenant'] = $tenant;
    $admin = settingsPerson(['settings.view', 'branding.edit'], 'Look Role');
    Illuminate\Support\Facades\Storage::fake(brandDisk());
    config(['media.disk' => brandDisk(), 'media.sse' => false]);
    brandSave($admin, $changes)->assertOk();
    brandPublish($admin)->assertOk();

    return $admin;
}

/** @return array{0: App\Models\Tenant, 1: Closure(): Illuminate\Foundation\Testing\TestCase, 2: string} a visitor with one message */
function brandVisitor(string $says = 'Where is my withdrawal?'): array
{
    [$tenant, , $key] = widgetFixture();
    resetWidgetClient();
    $session = widgetSession($key);
    [$token, $cookie] = [$session->json('token'), visitorCookieFrom($session)];
    Queue::fake();
    widgetClient($key, $token, $cookie)->postJson('/api/widget/v1/messages', ['client_message_id' => 'cm_b1', 'kind' => 'text', 'body' => $says])->assertStatus(202);
    drainWebchatInbound();
    bindTenant($tenant);

    return [$tenant, static fn () => widgetClient($key, $token, $cookie), $key];
}

it('gives the website chat the color of the company, its links and the names of its languages, and leaves a color of its own', function (): void {
    [$tenant, $visitor] = brandVisitor();
    $before = $visitor()->getJson('/api/widget/v1/config?language=en')->assertOk()->json();
    expect($before['config']['appearance']['brand'])->toBeNull()->and($before['links'])->toBe([])->and($before['language_names'])->toBe(['en' => 'English', 'am' => 'አማርኛ']);

    brandHere($tenant, ['colors.primary' => '#2f5ac8', 'links' => [['label' => ['en' => 'Privacy', 'am' => 'ግላዊነት'], 'url' => 'https://selam.example/privacy']]]);
    $after = $visitor()->getJson('/api/widget/v1/config?language=am')->assertOk()->json();
    expect($after['config']['appearance']['brand'])->toMatchArray(['accent' => '#2f5ac8'])->and($after['links'])->toBe([['label' => 'ግላዊነት', 'url' => 'https://selam.example/privacy']]);

    $look = app(App\Domain\Branding\WidgetLook::class);
    bindTenant($tenant);
    expect($look->on(['appearance' => ['brand' => ['accent' => '#a03030']]])['appearance']['brand']['accent'])->toBe('#a03030');

    // In the dark chat every color is the shade that can be read there, also one that is nearly black.
    foreach ([$after['config']['appearance']['brand'], ...array_map(static fn (string $c): array => $look->on(['appearance' => ['brand' => ['accent' => $c]]])['appearance']['brand'], ['#7a1fa2', '#a03030', '#101040'])] as $brand) {
        expect(ContrastValidator::ratio($brand['accent_dark'], ThemeTokens::DARK['panel']))->toBeGreaterThanOrEqual(ContrastValidator::AA_TEXT);
    }
});

it('sends a visitor their own chat by email, in the look of the company, without notes, and keeps no address', function (): void {
    Mail::fake();
    [$tenant, $visitor] = brandVisitor('Where is my withdrawal? <b>ጥያቄ</b>');
    brandHere($tenant, ['product_name' => 'Selam Support']);
    $conversation = Conversation::query()->where('channel', 'webchat')->sole();
    app(App\Domain\Conversations\Notes\NotesWriter::class)->addSystemNote($conversation, 'STAFF ONLY: verify the deposit');

    $visitor()->postJson('/api/widget/v1/transcript', ['email' => 'visitor@example.com'])->assertNotFound(); // this company has the file
    bindTenant($tenant);
    app(SettingsRepository::class)->set('widget.transcript.mode', 'email', AuditActor::PlatformAdmin, tenantSurface: false);
    $visitor()->postJson('/api/widget/v1/transcript', ['email' => 'not an address'])->assertStatus(422);
    $visitor()->postJson('/api/widget/v1/transcript', ['email' => 'visitor@example.com', 'language' => 'am'])->assertOk()->assertExactJson(['sent' => true]);

    Mail::assertQueued(WrittenMail::class, static function (WrittenMail $mail): bool {
        $html = (string) $mail->email?->html;
        expect($mail->hasTo('visitor@example.com'))->toBeTrue()->and($html)->toContain('Selam Support')->toContain('Where is my withdrawal? &lt;b&gt;ጥያቄ&lt;/b&gt;')->not->toContain('STAFF ONLY')
            ->and($mail->email?->subject)->toContain('Selam Support')->and((string) $mail->email?->text)->toContain('Where is my withdrawal?')->not->toContain('STAFF ONLY');

        return true;
    });
    bindTenant($tenant);
    $entry = auditPayloads('conversation.transcript_emailed')[0];
    expect($entry)->toHaveKey('lines')->and(json_encode($entry))->not->toContain('visitor@example.com');
});

it('sends few of them, whoever asks', function (): void {
    Mail::fake();
    [$tenant, $visitor, $key] = brandVisitor();
    app(SettingsRepository::class)->set('widget.transcript.mode', 'email', AuditActor::PlatformAdmin, tenantSurface: false);
    foreach (range(1, 3) as $ignored) {
        $visitor()->postJson('/api/widget/v1/transcript', ['email' => 'visitor@example.com'])->assertOk();
    }
    $visitor()->postJson('/api/widget/v1/transcript', ['email' => 'visitor@example.com'])->assertStatus(429)->assertJsonPath('code', 'rate_limited');

    // Another visitor, the same address: three a day are three a day.
    resetWidgetClient();
    $session = widgetSession($key);
    widgetClient($key, $session->json('token'), visitorCookieFrom($session))->postJson('/api/widget/v1/messages', ['client_message_id' => 'cm_b2', 'kind' => 'text', 'body' => 'hi'])->assertStatus(202);
    drainWebchatInbound();
    widgetClient($key, $session->json('token'), visitorCookieFrom($session))->postJson('/api/widget/v1/transcript', ['email' => 'Visitor@example.com'])->assertStatus(429);
    Mail::assertQueuedCount(3);
});

it('prints and exports with the name and the mark of the company in the file itself', function (): void {
    [, $admin] = brandScene();
    $logo = brandUpload($admin, 'logo_light', 'mark.png', brandPng(400, 100))->assertCreated()->json('asset.id');
    brandSave($admin, ['product_name' => 'Selam Support', 'logo_light' => $logo])->assertOk();
    brandPublish($admin)->assertOk();
    $paper = app(App\Domain\Branding\PaperLook::class)->now();
    expect($paper['product'])->toBe('Selam Support')->and($paper['logo'])->toStartWith('data:image/png;base64,');
    $page = view('inbox.print', ['messages' => [], 'watermark' => 'x', 'conversationId' => 'x', 'paper' => $paper])->render();
    expect($page)->toContain('data:image/png;base64,')->toContain('alt="Selam Support"');
});

it('shows an error page in the look and the language of who is there, with one way on', function (): void {
    [$tenant, $admin] = brandScene();
    brandSave($admin, ['product_name' => 'Selam Support', 'colors.primary' => '#2f5ac8'])->assertOk();
    brandPublish($admin)->assertOk();
    config(['app.debug' => false]);

    $signedIn = settingsPage($admin, '/quotas-that-are-not-there')->assertNotFound();
    expect($signedIn->getContent())->toContain('data-testid="error-page"')->toContain('There is no page here')->toContain('Selam Support')->toContain('--ds-accent:#2f5ac8');

    // Nobody signed in, no route, no middleware: the closed cookie says whose browser this is.
    auth('staff')->logout();
    app(TenantContext::class)->clear();
    $closed = Crypt::encryptString(CookieValuePrefix::create(GuestBrand::COOKIE, Crypt::getKey()).$tenant->identifier());
    $this->withUnencryptedCookies([GuestBrand::COOKIE => $closed, 'locale' => 'am'])->get('https://localhost/no/such/address')->assertNotFound()->assertSee('እዚህ ምንም ገጽ የለም')->assertSee('Selam Support')->assertSee('lang="am"', false);
    // Closed for another cookie, it opens nothing here.
    app(TenantContext::class)->clear();
    $wrong = Crypt::encryptString(CookieValuePrefix::create('other', Crypt::getKey()).$tenant->identifier());
    $this->withUnencryptedCookies([GuestBrand::COOKIE => $wrong, 'locale' => 'en'])->get('https://localhost/no/such/address')->assertNotFound()->assertSee('There is no page here');
});

it('still has an error page when nothing can be read', function (int $status): void {
    config(['app.debug' => false]);
    $away = true;
    DB::connection()->beforeExecuting(static function () use (&$away): void {
        if ($away) {
            throw new RuntimeException('the database is away');
        }
    });
    Illuminate\Support\Facades\Route::get('/fixture-breaks', static fn () => $status === 500 ? throw new RuntimeException('secret detail') : abort($status));
    $answer = $this->get('https://localhost/fixture-breaks')->assertStatus($status);
    $away = false;
    expect($answer->getContent())->toContain('data-code="'.$status.'"')->not->toContain('secret detail')->not->toContain('errors.'.$status);
})->with([403, 419, 429, 500, 503]);

it('sends no chat by email while everything we send is held, and says so', function (): void {
    Mail::fake();
    [$tenant, $visitor] = brandVisitor();
    bindTenant($tenant);
    app(SettingsRepository::class)->set('widget.transcript.mode', 'email', AuditActor::PlatformAdmin, tenantSurface: false);
    app(SettingsRepository::class)->set('messaging.hold_all_sends', true);
    $visitor()->postJson('/api/widget/v1/transcript', ['email' => 'visitor@example.com'])->assertStatus(503)->assertJsonPath('code', 'mail_unavailable');
    Mail::assertNothingQueued();
    bindTenant($tenant);
    app(SettingsRepository::class)->set('messaging.hold_all_sends', false);
    $visitor()->postJson('/api/widget/v1/transcript', ['email' => 'visitor@example.com'])->assertOk();
    Mail::assertQueuedCount(1);
});
