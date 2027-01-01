<?php

declare(strict_types=1);

use App\Domain\Branding\Checks\EmailSafety;
use App\Domain\Branding\Checks\LinkRule;
use App\Domain\Branding\Emails\Emails;
use App\Domain\Branding\Emails\EmailTemplates;
use App\Domain\Branding\Senders\SenderDomains;
use App\Domain\Branding\ThemePayload;
use App\Domain\Branding\ThemeStore;
use App\Mail\WrittenMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

require_once __DIR__.'/BrandingSupport.php';

/* Doc 16 T-02, FS-02, SEC-02, SEC-03, EC-08, EC-11, AC-09: what a company sends, in whose name, and what cannot be put into it. */

it('uses an address of the company only while its DNS says so, and goes back to it by itself', function (): void {
    [, $admin] = brandScene();
    brandDns(['na1._domainkey.mail.selam.example' => ['v=DKIM1; k=rsa; p='], '_dmarc.mail.selam.example' => ['v=DMARC1; p=none']] + brandRecords('mail.selam.example')); // a key that was taken back is no key
    config(['mail.from.address' => 'no-reply@platform.example', 'mail.from.name' => 'The Platform']);
    brandSave($admin, ['senders.auth.address' => 'no-reply@mail.selam.example', 'senders.auth.name' => 'Selam'])->assertOk();

    $seen = settingsApi($admin, 'POST', '/branding/senders/check')->assertOk()->json('senders.auth');
    expect($seen['state']['state'])->toBe('waiting')->and($seen['missing'])->toBe('DKIM')->and($seen['records'][2]['name'])->toBe('na1._domainkey.mail.selam.example');
    $emails = app(Emails::class);
    $draft = app(ThemeStore::class)->draft();
    expect($emails->sender($draft, 'auth'))->toBe(['no-reply@platform.example', 'The Platform']);

    brandDns(brandRecords('mail.selam.example'));
    expect(app(SenderDomains::class)->observe())->toBe(1)->and(app(Emails::class)->sender($draft, 'auth'))->toBe(['no-reply@mail.selam.example', 'Selam']);

    // The key disappears one night: mail goes on, from the platform, and it is written down once.
    brandDns(['na1._domainkey.mail.selam.example' => []] + brandRecords('mail.selam.example'));
    expect(app(SenderDomains::class)->observe())->toBe(1)->and(app(SenderDomains::class)->observe())->toBe(0)
        ->and(app(Emails::class)->sender($draft, 'auth'))->toBe(['no-reply@platform.example', 'The Platform'])
        ->and(array_column(auditPayloads('branding.sender_state_changed'), 'new_state'))->toBe(['verified', 'lapsed'])
        ->and(waitingEvents('branding.sender_state_changed'))->toHaveCount(2);

    // An address book that does not answer says nothing about the address.
    brandDns(array_map(static fn (): ?array => null, brandRecords('mail.selam.example')));
    expect(app(SenderDomains::class)->observe())->toBe(0);
    brandDns(brandRecords('mail.selam.example'));
    expect(app(SenderDomains::class)->observe())->toBe(1)->and(app(Emails::class)->sender($draft, 'auth')[0])->toBe('no-reply@mail.selam.example');
});

it('offers no way to call an address good', function (): void {
    [, $admin] = brandScene();
    brandDns([]);
    brandSave($admin, ['senders.notifications.address' => 'hello@selam.example'])->assertOk();
    brandSave($admin, ['senders.notifications.state' => 'verified'])->assertStatus(422);
    settingsApi($admin, 'POST', '/branding/senders/check', ['state' => 'verified', 'verified' => true])->assertOk()->assertJsonPath('senders.notifications.state.state', 'waiting');
    // Mail to customers waits for the records; mail to the team says so and is sent from the platform.
    brandPublish($admin)->assertStatus(422);
    brandSave($admin, ['senders.notifications.address' => '', 'senders.reports.address' => 'reports@selam.example'])->assertJsonPath('report.failures', []);
    brandPublish($admin)->assertOk();
});

it('lays every email out in every language of the company, inside what mail programs read', function (string $key, string $language): void {
    brandScene();
    $payload = ThemePayload::with(app(ThemeStore::class)->live()['payload'], 'links', [['label' => ['en' => 'Privacy', 'am' => 'ግላዊነት'], 'url' => 'https://selam.example/privacy']]);
    $email = app(Emails::class)->look($key, $language, EmailTemplates::sample($key, $language), $payload);

    expect($email->html)->not->toBeNull()->and(EmailSafety::problem((string) $email->html))->toBeNull()
        ->and($email->text)->not->toBe('')->and($email->subject)->not->toMatch('/:\w/')
        ->and((string) $email->html)->toContain($language === 'am' ? 'ግላዊነት' : 'Privacy');
    if (isset(EmailTemplates::get($key)['sample']['link'])) {
        // The destination can be read, and the plain copy holds it too.
        expect($email->text)->toContain('https://localhost')->and(substr_count((string) $email->html, 'https://localhost'))->toBeGreaterThanOrEqual(2);
    }
})->with(array_keys(EmailTemplates::ALL))->with(['en', 'am']);

it('lets no name of a company become a part of the email', function (): void {
    [, $admin] = brandScene();
    $nasty = 'Selam</title><script>alert(1)</script><a href="https://evil.example">x</a>';
    brandSave($admin, ['product_name' => mb_substr($nasty, 0, 80), 'email.address.en' => $nasty, 'email.legal.en' => $nasty."\r\nBcc: all@evil.example"])->assertOk();
    $draft = app(ThemeStore::class)->draft();
    foreach (array_keys(EmailTemplates::ALL) as $key) {
        $email = app(Emails::class)->look($key, 'en', EmailTemplates::sample($key, 'en'), $draft);
        expect((string) $email->html)->not->toContain('<script')->not->toContain('href="https://evil')->and($email->subject)->not->toContain("\n");
    }
});

it('stops a link that is no plain https address', function (string $url, ?string $problem): void {
    expect(LinkRule::problem($url))->toBe($problem);
})->with([
    ['https://selam.example/privacy', null], ['https://xn--bcher-kva.example/', null], ['http://selam.example', 'http'], ['javascript:alert(1)', 'script'], ["\tjavascript:alert(1)", 'script'],
    ['JaVaScRiPt:alert(1)', 'script'], ['data:text/html,x', 'script'], ['//selam.example', 'address'], ['/privacy', 'address'], ['https://bank.example@evil.example/', 'address'],
    ['https://localhost/x', 'address'], ['https://10.0.0.1/', 'address'], ['ftp://selam.example', 'address'], ['', 'empty'], ['   ', 'empty'], ['https://', 'address'],
]);

it('wants every link and every text in each language customers use', function (): void {
    [, $admin] = brandScene();
    $report = brandSave($admin, ['links' => [['label' => ['en' => 'Privacy'], 'url' => 'https://selam.example/p']], 'login.welcome.en' => 'Welcome'])->assertOk()->json('report');
    expect(array_column($report['failures'], 'field'))->toBe(['links.0.label.am', 'login.welcome.am']);
    brandSave($admin, ['links' => [['label' => ['en' => 'Privacy', 'am' => 'ግላዊነት'], 'url' => 'https://selam.example/p']], 'login.welcome.am' => 'እንኳን ደህና መጡ'])->assertJsonPath('report.failures', []);
});

it('puts one email back to an earlier look and leaves the others', function (): void {
    [, $admin] = brandScene();
    brandSave($admin, ['colors.primary' => '#2f5ac8'])->assertOk();
    brandPublish($admin)->assertOk();
    settingsApi($admin, 'POST', '/branding/emails/reset/hold', ['version' => 2])->assertNotFound(); // the live one is no earlier one
    settingsApi($admin, 'POST', '/branding/emails/reset/hold', ['version' => 1, 'reason' => 'Broken in one mail program'])->assertOk();

    $make = static fn (string $key): string => (string) app(Emails::class)->make($key, 'en', EmailTemplates::sample($key, 'en'))->html;
    expect($make('reset'))->toContain('#22211d')->not->toContain('#2f5ac8')->and($make('invitation'))->toContain('#2f5ac8')
        ->and(auditPayloads('branding.email_template_pinned')[0])->toMatchArray(['template' => 'reset', 'pinned_version' => 1]);

    settingsApi($admin, 'DELETE', '/branding/emails/reset/hold')->assertOk();
    expect($make('reset'))->toContain('#2f5ac8')->and(auditPayloads('branding.email_template_released'))->toHaveCount(1);
    settingsApi($admin, 'DELETE', '/branding/emails/nothing/hold')->assertNotFound();
});

it('sends a test in the look of the draft to the person who asked and to nobody else', function (): void {
    Mail::fake();
    [, $admin] = brandScene();
    brandSave($admin, ['product_name' => 'Selam Draft'])->assertOk();
    settingsApi($admin, 'POST', '/branding/emails/reset/test', ['language' => 'am', 'to' => 'someone@else.example'])->assertOk();
    Mail::assertQueued(WrittenMail::class, 1);
    Mail::assertQueued(WrittenMail::class, static fn (WrittenMail $mail): bool => $mail->hasTo($admin->getAttribute('email')) && ! $mail->hasTo('someone@else.example') && str_contains((string) $mail->email?->html, 'Selam Draft'));
    foreach (range(1, 6) as $ignored) {
        $last = settingsApi($admin, 'POST', '/branding/emails/reset/test');
    }
    $last->assertStatus(429);
});

it('sends the words alone when the look of an email cannot be drawn', function (): void {
    [, $admin] = brandScene();
    $theme = app(ThemeStore::class)->live()['payload'];
    app('view')->composer('mail.frame', static fn () => throw new RuntimeException('the layout is broken'));
    $email = app(Emails::class)->look('reset', 'en', EmailTemplates::sample('reset', 'en'), $theme);
    expect($email->html)->toBeNull()->and($email->text)->toContain('https://localhost/reset-password')
        ->and(DB::table('inbox_notifications')->count())->toBe(0, 'a preview tells nobody');

    // FS-02: a real one goes out the same way, and who can repair it hears of it once.
    $send = static fn () => app(Emails::class)->make('reset', 'en', EmailTemplates::sample('reset', 'en'));
    expect($send()->html)->toBeNull()->and($send()->text)->toContain('https://localhost/reset-password');
    $told = DB::table('inbox_notifications')->get(['user_id', 'category', 'payload']);
    expect($told)->toHaveCount(1)->and($told[0]->user_id)->toBe($admin->identifier())->and($told[0]->category)->toBe('notify.workspace.email_plain');
});

it('looks the addresses of every company up once an hour', function (): void {
    [$tenant, $admin] = brandScene();
    brandSave($admin, ['senders.auth.address' => 'no-reply@mail.selam.example'])->assertOk();
    brandDns(brandRecords('mail.selam.example'));
    try {
        expect(runScheduledCommand('branding:check-senders'))->toBe(0);
        bindTenant($tenant);
        expect(DB::table('sender_domains')->value('state'))->toBe('verified');
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('FR-04: shows every email as it will go out, with the draft, the live look or an earlier one', function (): void {
    [, $admin] = brandScene();
    $look = static fn (string $query = '') => settingsApi($admin, 'GET', '/branding/emails/'.array_key_first(EmailTemplates::ALL).$query);
    $live = $look('?language=en')->assertOk();
    expect($live->json())->toHaveKeys(['subject', 'html', 'text', 'from'])->and($live->json('subject'))->not->toBe('')->and($live->json('html'))->toContain('<html');

    brandSave($admin, ['product_name' => 'Selam Support'])->assertOk();
    expect($look('?language=am')->assertOk()->json('html'))->toContain('Selam Support')->toContain('lang="am"')
        ->and($look('?language=en&version=1')->assertOk()->json('html'))->not->toContain('Selam Support');
    $look('?language=en&version=99')->assertNotFound();
    settingsApi($admin, 'GET', '/branding/emails/invented?language=en')->assertNotFound();
});

it('asks whose domain it is, and lets one company have it', function (): void {
    [, $first] = brandScene();
    $records = brandRecords('selam.example');
    brandDns(['_support-verify.selam.example' => []] + $records);
    brandSave($first, ['senders.auth.address' => 'help@selam.example'])->assertOk();
    // Everything that is the same for every company is there. That is not enough.
    settingsApi($first, 'POST', '/branding/senders/check')->assertOk()->assertJsonPath('senders.auth.state.state', 'waiting')->assertJsonPath('senders.auth.missing', __('branding.screen.senders.proof'));
    brandDns($records);
    settingsApi($first, 'POST', '/branding/senders/check')->assertOk()->assertJsonPath('senders.auth.state.state', 'verified');
    $tenant = $GLOBALS['__settings_tenant'];

    [, $other] = settingsScene(['settings.view', 'settings.edit', 'branding.edit']);
    brandSave($other, ['senders.auth.address' => 'help@selam.example'])->assertOk();
    settingsApi($other, 'POST', '/branding/senders/check')->assertOk()->assertJsonPath('senders.auth.state.state', 'waiting')->assertJsonPath('senders.auth.state.owner', false);
    expect(app(SenderDomains::class)->mayBeUsed('help@selam.example'))->toBeFalse();

    // Also with its own record there: the domain is with the first company as long as that one has it.
    $theirs = brandRecords('selam.example');
    expect($theirs['_support-verify.selam.example'])->not->toBe($records['_support-verify.selam.example']);
    brandDns($theirs);
    settingsApi($other, 'POST', '/branding/senders/check')->assertOk()->assertJsonPath('senders.auth.state.state', 'waiting')->assertJsonPath('senders.auth.state.elsewhere', true);

    // The first company loses it the next time anybody looks, and then the second one has it.
    $there = $GLOBALS['__settings_tenant'];
    bindTenant($tenant);
    expect(app(SenderDomains::class)->observe())->toBe(1)->and(app(SenderDomains::class)->mayBeUsed('help@selam.example'))->toBeFalse();
    bindTenant($there);
    expect(app(SenderDomains::class)->observe())->toBe(1)->and(app(SenderDomains::class)->mayBeUsed('help@selam.example'))->toBeTrue();
});
