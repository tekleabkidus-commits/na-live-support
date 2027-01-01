<?php

declare(strict_types=1);

use App\Domain\Hours\CalendarWriter;
use App\Domain\Settings\Transfer\ConfigFile;
use App\Domain\Settings\Transfer\Configuration;
use App\Domain\Settings\Transfer\TransferRefused;
use App\Domain\Settings\Transfer\Transfers;
use App\Domain\Translations\TextOverrides;
use App\Jobs\Settings\RunImport;
use App\Models\User;
use App\Support\Flags\FeatureRegistry;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/SettingsSupport.php';
require_once __DIR__.'/../Branding/BrandingSupport.php';

/* Doc 16 FR-13, T-07, BR-07, SEC-04, EC-08, FS-04, AC-08; B6-S15 O01 to O07. */

const TRANSFER_RIGHTS = ['settings.view', 'settings.edit', 'features.toggle', 'languages.manage', 'branding.edit', 'sla.policies.edit'];

/** @param callable(array<string, mixed>): array<string, mixed> $change */
function transferFile(?callable $change = null): string
{
    $content = app(Configuration::class)->now();

    return app(ConfigFile::class)->write($change === null ? $content : $change($content));
}

function transferOpen(User $by, string $json, string $name = 'staging.json'): string
{
    return app(Transfers::class)->open($json, $name, $by);
}

/** @return array<string, array<string, mixed>> the rows that differ, by key */
function transferRows(string $id, bool $all = false): array
{
    $rows = [];
    foreach (app(Transfers::class)->lines($id) as $group) {
        foreach ($group['rows'] as $row) {
            if ($all || $row['verdict'] !== 'same') {
                $rows[$row['key']] = $row + ['group' => $group['group']];
            }
        }
    }

    return $rows;
}

/** The worker does what waits. */
function transferWork(string $id, User $by, ?string $only = null): void
{
    app()->call([new RunImport($id, $by->identifier(), $only), 'handle']);
    bindTenant($GLOBALS['__settings_tenant']);
}

/** @return array{0: mixed, 1: User} */
function settingsTransferScene(): array
{
    Queue::fake();

    return settingsScene(TRANSFER_RIGHTS);
}

it('writes a file with everything FR-13 names, and nothing that belongs to a person, a stop or the platform', function (): void {
    [, $admin] = settingsTransferScene();
    app(SettingsRepository::class)->set('tickets.autoclose.hours', 9);
    app(TextOverrides::class)->put('settings.group.general', 'en', 'Basics', $admin->identifier());
    $calendar = app(CalendarWriter::class)->create('Main', 'Africa/Addis_Ababa', ['1' => [['open' => '08:00', 'close' => '17:00']]], $admin->identifier(), true);
    app(CalendarWriter::class)->addHoliday($calendar, '2027-01-07', 'Genna', true, $admin->identifier());

    $response = settingsApi($admin, 'GET', '/transfer/export')->assertOk();
    expect($response->headers->get('content-disposition'))->toMatch('/attachment; filename="[a-z0-9-]+-config-\d{4}-\d{2}-\d{2}\.json"/');
    $file = json_decode((string) $response->getContent(), true);
    $content = $file['content'];
    expect(array_keys($file))->toBe(['signature', 'content'])
        ->and($content['settings']['tickets.autoclose.hours'])->toBe(9)
        ->and($content['texts'])->toBe(['en' => ['settings.group.general' => 'Basics']])
        ->and($content['calendars'][0])->toMatchArray(['name' => 'Main', 'default' => true, 'holidays' => [['date' => '2027-01-07', 'name' => 'Genna', 'yearly' => true]]])
        ->and($content['flags'])->toHaveKey('telegram.enabled')->not->toHaveKey('automation.rules_pause')
        ->and($content['settings'])->not->toHaveKey('messaging.hold_all_sends')
        ->and(array_filter(array_keys($content['settings']), static fn (string $key): bool => str_starts_with($key, 'quota.')))->toBe([])
        ->and(auditPayloads('config.exported')[0]['counts']['settings'])->toBe(count($content['settings']));
});

it('has no shape a secret could take: every secret of the registry is refused at the door', function (): void {
    settingsTransferScene();
    $file = app(ConfigFile::class);
    $secrets = array_filter(require base_path('registries/settings.php'), static fn (array $row): bool => $row['type'] === 'encrypted-string');
    expect($secrets)->not->toBe([]);
    foreach ($secrets as $row) {
        expect(fn (): mixed => $file->setting($row['key'], 'hunter2'))->toThrow(InvalidArgumentException::class)
            ->and(app(Configuration::class)->now()['settings'])->not->toHaveKey($row['key']);
    }
    // The injection of AC-08: somebody puts one into the content by hand. Writing fails, not only the reader.
    $key = array_values($secrets)[0]['key'];
    expect(fn (): string => transferFile(static function (array $c) use ($key): array {
        $c['settings'][$key] = 'hunter2';

        return $c;
    }))->toThrow(InvalidArgumentException::class);
});

it('reads a file only when this platform signed it and is not older than it', function (): void {
    [, $admin] = settingsTransferScene();
    $reason = static function (string $json) use ($admin): string {
        try {
            transferOpen($admin, $json);
        } catch (TransferRefused $refused) {
            return $refused->reason.' '.$refused->sentence();
        }

        return 'read';
    };
    $good = transferFile();
    expect($reason($good))->toBe('read')
        ->and($reason('{"a":1}'))->toStartWith('unreadable')->and($reason('not json'))->toStartWith('unreadable')
        ->and($reason(str_replace('"tickets.autoclose.hours": ', '"tickets.autoclose.hours": 1', $good)))->toStartWith('signature')
        ->and($reason(transferFile(static fn (array $c): array => ['platform' => '1.99.0'] + $c)))->toStartWith('newer')->toContain('1.99.0')->toContain(ConfigFile::version())
        ->and($reason(transferFile(static fn (array $c): array => ['schema' => 2] + $c)))->toStartWith('newer');
    config(['platform.file_key' => 'the key of another platform']);
    expect($reason($good))->toStartWith('signature')
        ->and(DB::table('config_transfer_rows')->distinct()->count('transfer_id'))->toBe(1, 'a refused file leaves nothing behind');
});

it('a file of this workspace changes nothing, whatever is in it', function (): void {
    [, $admin] = settingsTransferScene();
    app(SettingsRepository::class)->set('tickets.autoclose.hours', 9);
    app(CalendarWriter::class)->create('Main', 'Africa/Addis_Ababa', ['1' => [['open' => '08:00', 'close' => '17:00']]], $admin->identifier(), true);
    $id = transferOpen($admin, transferFile());
    expect(transferRows($id))->toBe([])->and(count(transferRows($id, true)))->toBeGreaterThan(100);
    settingsPage($admin, '/transfer/'.$id)->assertOk();
});

it('says about every row what it is, before anything is applied', function (): void {
    [, $admin] = settingsTransferScene();
    app(SettingsRepository::class)->set('sms.default_gateway_id', '');
    $id = transferOpen($admin, transferFile(static function (array $c): array {
        $c['workspace'] = 'Habesha Support';
        $c['workspace_id'] = (string) Str::uuid7();
        $c['settings'] = ['tickets.autoclose.hours' => 14, 'auth.password.min_length' => 4, 'tenant.company_name' => 'Habesha Support', 'made.up' => 1, 'media.max_mb' => 7, 'sms.default_gateway_id' => ['named' => 'Geez'], 'tenant.display_timezone' => 'UTC'] + $c['settings'];
        $c['flags']['voice.enabled'] = false;
        $c['flags']['telegram.enabled'] = false;
        $c['flags']['made.up'] = true;
        $c['texts'] = ['en' => ['settings.group.general' => 'Basics', 'no.such.key' => 'x', 'inbox.shortcuts.label_send' => '<script>']];
        $c['notifications'] = ['Nobody' => ['sla' => ['email' => ['on' => true, 'locked' => false, 'reason' => null]]]];
        $c['look']['fields']['colors.accent'] = '#c4007a';
        $c['look']['fields']['font'] = 'comic';
        $c['look']['fields']['senders.auth.address'] = 'help@habesha.example';

        return $c;
    }));
    $rows = transferRows($id);
    $said = static fn (string $key): string => $rows[$key]['verdict'].($rows[$key]['ticked'] ? ' ticked' : '').($rows[$key]['why'] === null ? '' : ': '.$rows[$key]['why']);
    expect($said('tickets.autoclose.hours'))->toBe('ready ticked')
        ->and($said('auth.password.min_length'))->toStartWith('blocked: ')->toContain('10')
        ->and($said('tenant.company_name'))->toBe('look: '.__('transfer.why.other_name'))
        ->and($said('made.up'))->toStartWith('blocked')
        ->and($rows['media.max_mb'])->toMatchArray(['now' => '25 MB', 'verdict' => 'blocked', 'why' => __('transfer.why.held')])
        ->and($said('sms.default_gateway_id'))->toContain('Geez')->toStartWith('blocked')
        ->and($said('tenant.display_timezone'))->toStartWith('look: ')
        ->and($said('voice.enabled'))->toStartWith('look')
        ->and($said('telegram.enabled'))->toBe('look: '.__('transfer.why.flag_channel'))
        ->and($said('en:settings.group.general'))->toBe('ready ticked')
        ->and($said('en:no.such.key'))->toStartWith('blocked')
        ->and($said('sla|email|Nobody'))->toBe('blocked: '.__('transfer.why.no_role', ['name' => 'Nobody']))
        ->and($said('colors.accent'))->toBe('ready ticked')
        ->and($said('font'))->toStartWith('blocked')
        ->and($said('senders.auth.address'))->toBe('look: '.__('transfer.why.sender'))
        ->and(app(SettingsRepository::class)->get('tickets.autoclose.hours'))->not->toBe(14, 'looking changes nothing');

    // A row that cannot be applied cannot be ticked by any path: not by the door, not in the table.
    $blocked = $rows['auth.password.min_length']['id'];
    settingsApi($admin, 'POST', "/transfer/{$id}/apply", ['rows' => [$blocked]])->assertStatus(422)->assertJsonPath('refusal_code', 'nothing');
    expect(fn (): int => DB::transaction(static fn (): int => DB::table('config_transfer_rows')->where('id', $blocked)->update(['is_selected' => true])))->toThrow(Illuminate\Database\QueryException::class);
});

it('applies what is ticked and only that, each with its own entry in the audit log', function (): void {
    [, $admin] = settingsTransferScene();
    $role = (string) $admin->role?->getAttribute('name');
    $id = transferOpen($admin, transferFile(static function (array $c) use ($role): array {
        $c['settings']['tickets.autoclose.hours'] = 14;
        $c['settings']['sms.quiet_hours.calendar_id'] = ['named' => 'Main'];
        $c['calendars'] = [['name' => 'Main', 'timezone' => 'Africa/Addis_Ababa', 'weekdays' => ['1' => [['open' => '08:00', 'close' => '17:00']]], 'default' => true, 'department' => null, 'holidays' => [['date' => '2027-01-07', 'name' => 'Genna', 'yearly' => true]]]];
        $c['flags']['voice.enabled'] = false;
        $c['texts'] = ['en' => ['inbox.shortcuts.label_send' => 'Send it']];
        $c['languages']['om'] = ['on' => true, 'customers' => false];
        $c['notifications'] = [$role => ['sla' => ['email' => ['on' => true, 'locked' => true, 'reason' => 'We promised it.']]]];
        $c['look']['fields']['colors.accent'] = '#c4007a';

        return $c;
    }));
    $rows = transferRows($id);
    expect(array_values(array_unique(array_column($rows, 'verdict'))))->toEqualCanonicalizing(['ready', 'look']);
    $ticked = array_column(array_diff_key($rows, ['en:inbox.shortcuts.label_send' => true]), 'id');
    settingsApi($admin, 'POST', "/transfer/{$id}/apply", ['rows' => $ticked])->assertOk()->assertJsonPath('state', 'running');
    Queue::assertPushed(RunImport::class, 1);
    settingsApi($admin, 'POST', "/transfer/{$id}/apply", ['rows' => $ticked])->assertStatus(409); // pressed twice
    transferWork($id, $admin);
    transferWork($id, $admin); // the job came twice

    $after = transferRows($id);
    $settings = app(SettingsRepository::class);
    expect(array_count_values(array_map(static fn (array $r): string => $r['outcome'] ?? 'none', $after)))->toEqualCanonicalizing(['none' => 1, 'applied' => count($rows) - 1])
        ->and($settings->get('tickets.autoclose.hours'))->toBe(14)
        ->and($settings->get('sms.quiet_hours.calendar_id'))->toBe(DB::table('business_calendars')->where('name', 'Main')->value('id'))
        ->and(DB::table('business_calendar_holidays')->pluck('name')->all())->toBe(['Genna'])
        ->and(app(FeatureRegistry::class)->active('voice.enabled'))->toBeFalse()
        ->and(DB::table('translation_overrides')->count())->toBe(0)
        ->and(app(App\Domain\Notifications\Choices::class)->role((string) $admin->getAttribute('role_id'))['sla']['email'])->toMatchArray(['on' => true, 'mandated' => true, 'reason' => 'We promised it.'])
        ->and(app(App\Domain\Branding\ThemeStore::class)->draft()['colors']['accent'] ?? null)->toBe('#c4007a')
        ->and(app(App\Domain\Branding\ThemeStore::class)->live()['payload']['colors']['accent'])->not->toBe('#c4007a', 'a look is published by a person who has seen it');
    // Each applied row names an entry, no two the same, and the entry is about that row.
    $entries = array_filter(array_column($after, 'audit'));
    expect(count(array_unique($entries)))->toBe(count($rows) - 1)
        ->and(DB::table('audit_log')->where('id', $after['tickets.autoclose.hours']['audit'])->value('action_key'))->toBe('tenant.setting_changed')
        ->and(auditPayloads('config.imported'))->toHaveCount(1)
        ->and(auditPayloads('config.imported')[0]['counts'])->toMatchArray(['failed' => 0, 'applied' => count($rows) - 1, 'not_attempted' => 0])
        ->and(waitingEvents('config.imported')[0])->toMatchArray(['applied' => count($rows) - 1, 'failed' => 0]);
});

it('stops at the first that fails, keeps what was applied, and goes on from there', function (): void {
    [, $admin] = settingsTransferScene();
    $settings = app(SettingsRepository::class);
    $was = $settings->get('tickets.autoclose.hours');
    $id = transferOpen($admin, transferFile(static function (array $c): array {
        $c['settings']['tickets.implicit_claim'] = false;
        $c['settings']['tickets.autoclose.hours'] = 14;
        $c['settings']['tickets.reopen.days'] = 5;

        return $c;
    }));
    $rows = transferRows($id);
    $order = array_keys(collect($rows)->sortBy(static fn (array $r): int => (int) DB::table('config_transfer_rows')->where('id', $r['id'])->value('position'))->all());
    [$first, $second, $third] = $order;
    // Somebody changes the second one after the list was made.
    $moved = ['tickets.implicit_claim' => true, 'tickets.autoclose.hours' => 21, 'tickets.reopen.days' => 9][$second];
    $settings->set($second, $moved);
    settingsApi($admin, 'POST', "/transfer/{$id}/apply", ['rows' => array_column($rows, 'id')])->assertOk();
    transferWork($id, $admin);
    $after = transferRows($id);
    expect([$after[$first]['outcome'], $after[$second]['outcome'], $after[$third]['outcome']])->toBe(['applied', 'failed', null])
        ->and($after[$second]['error'])->toContain((string) $moved)->and($settings->get($second))->toBe($moved)
        ->and(app(Transfers::class)->one($id)['state'])->toBe('stopped')->and(app(Transfers::class)->one($id)['counts'])->toMatchArray(['applied' => 1, 'failed' => 1, 'waiting' => 1]);

    settingsApi($admin, 'POST', "/transfer/{$id}/again", ['row' => null])->assertOk();
    transferWork($id, $admin);
    expect(transferRows($id)[$third]['outcome'])->toBe('applied')->and(app(Transfers::class)->one($id)['state'])->toBe('finished');

    settingsApi($admin, 'POST', "/transfer/{$id}/again", ['row' => $rows[$first]['id']])->assertStatus(422); // that one is applied
    settingsApi($admin, 'POST', "/transfer/{$id}/again", ['row' => $rows[$second]['id']])->assertOk();
    transferWork($id, $admin, $rows[$second]['id']);
    expect($settings->get($second))->toBe(['tickets.implicit_claim' => false, 'tickets.autoclose.hours' => 14, 'tickets.reopen.days' => 5][$second])
        ->and(app(Transfers::class)->one($id)['counts'])->toMatchArray(['applied' => 3, 'failed' => 0, 'waiting' => 0]);
});

it('asks for the right of every row when the list is made and again when it is applied', function (): void {
    [, $admin] = settingsTransferScene();
    $change = static function (array $c): array {
        $c['settings']['tickets.autoclose.hours'] = 14;
        $c['flags']['voice.enabled'] = false;

        return $c;
    };
    $file = transferFile($change);
    $half = settingsPerson(['settings.view', 'settings.edit'], 'Half An Admin');
    expect(transferRows(transferOpen($half, $file))['voice.enabled'])->toMatchArray(['verdict' => 'blocked', 'why' => __('transfer.why.no_right')]);

    $id = transferOpen($admin, $file);
    settingsApi($admin, 'POST', "/transfer/{$id}/apply", ['rows' => [transferRows($id)['voice.enabled']['id']]])->assertOk();
    DB::table('users')->where('id', $admin->identifier())->update(['role_id' => $half->getAttribute('role_id')]); // meanwhile they do another job
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUserId($admin->identifier());
    transferWork($id, $admin->fresh());
    expect(transferRows($id)['voice.enabled'])->toMatchArray(['outcome' => 'failed', 'error' => __('transfer.why.no_right')])->and(app(FeatureRegistry::class)->active('voice.enabled'))->toBeTrue();
});

it('never closes the last way in for customers, and takes nothing along that it did not say', function (): void {
    [, $admin] = settingsTransferScene();
    $rows = transferRows(transferOpen($admin, transferFile(static function (array $c): array {
        foreach (['telegram.enabled', 'livechat.enabled'] as $channel) {
            $c['flags'][$channel] = false;
        }
        $c['flags']['kb.enabled'] = false; // what needs it stays on in the file

        return $c;
    })));
    expect($rows['telegram.enabled'])->toMatchArray(['verdict' => 'blocked', 'why' => __('transfer.why.last_channel')])
        ->and($rows['kb.enabled']['verdict'])->toBe('look')->and($rows['kb.enabled']['why'])->toContain((string) __('flags.module.ai_chatbot.name'));
});

it('waits as a whole for a second person when the company wants two', function (): void {
    settingsTransferScene();
    [$first, $second] = [settingsPerson([...TRANSFER_RIGHTS, 'admin.roles.manage', 'admin.overrides.manage'], 'First'), settingsPerson([...TRANSFER_RIGHTS, 'admin.roles.manage', 'admin.overrides.manage'], 'Second')];
    app(SettingsRepository::class)->set('rbac.four_eyes', true);
    $id = transferOpen($first, transferFile(static function (array $c): array {
        $c['settings']['auth.password.min_length'] = 16;

        return $c;
    }));
    settingsApi($first, 'POST', "/transfer/{$id}/apply", ['rows' => array_column(transferRows($id), 'id')])->assertOk()->assertJsonPath('state', 'waiting');
    Queue::assertNotPushed(RunImport::class);
    settingsApi($first, 'DELETE', "/transfer/{$id}")->assertStatus(409);
    settingsApi($second, 'POST', '/changes/'.DB::table('pending_changes')->value('id'), ['decision' => 'approved'])->assertOk();
    Queue::assertPushed(RunImport::class, 1);
    transferWork($id, $first);
    expect(app(SettingsRepository::class)->get('auth.password.min_length'))->toBe(16);
});

it('takes a look with its pictures into another workspace', function (): void {
    [$tenant, $admin] = settingsTransferScene();
    Illuminate\Support\Facades\Storage::fake(brandDisk());
    config(['media.disk' => brandDisk(), 'media.sse' => false]);
    brandScanner(App\Domain\Conversations\Media\ScanVerdict::Clean);
    $asset = app(App\Domain\Branding\Assets\BrandAssets::class)->take('logo_light', Illuminate\Http\UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 40"><rect width="120" height="40" fill="#0a7a5a"/></svg>'), $admin->identifier());
    $desk = app(App\Domain\Branding\DraftDesk::class);
    $revision = $desk->save(['logo_light' => $asset['id'], 'product_name' => 'Selam Help'], $admin)['revision'];
    app(App\Domain\Branding\ThemePublisher::class)->publish((string) DB::table('theme_drafts')->value('id'), $revision, $admin);
    $file = transferFile();

    [$other, $there] = settingsScene(TRANSFER_RIGHTS);
    $id = transferOpen($there, $file);
    $rows = transferRows($id);
    expect($rows['logo_light'])->toMatchArray(['incoming' => 'logo.svg', 'verdict' => 'ready'])->and(app(Transfers::class)->one($id)['other'])->toBeTrue()
        ->and(json_encode(app(Transfers::class)->lines($id)))->not->toContain('base64')->not->toContain('PHN2Zy');
    settingsApi($there, 'POST', "/transfer/{$id}/apply", ['rows' => [$rows['logo_light']['id'], $rows['product_name']['id']]])->assertOk();
    transferWork($id, $there);
    $draft = app(App\Domain\Branding\ThemeStore::class)->draft() ?? [];
    expect($draft['product_name'])->toBe('Selam Help')->and($draft['logo_light'])->not->toBe($asset['id'])
        ->and(DB::table('brand_assets')->where('id', $draft['logo_light'])->value('tenant_id'))->toBe($other->identifier());
    // The same file once more: the picture is the same picture.
    app(App\Domain\Branding\ThemePublisher::class)->publish((string) DB::table('theme_drafts')->value('id'), (int) DB::table('theme_drafts')->value('revision'), $there);
    expect(transferRows(transferOpen($there, $file)))->not->toHaveKey('logo_light');
});

it('shows no list to another company, and the page to whoever may only read', function (): void {
    [, $admin] = settingsTransferScene();
    $id = transferOpen($admin, transferFile());
    $reader = settingsPerson(['settings.view'], 'Reader');
    settingsPage($reader, '/transfer')->assertOk();
    settingsPage($reader, '/transfer/'.$id)->assertOk();
    settingsApi($reader, 'GET', '/transfer/export')->assertStatus(403);
    settingsApi($reader, 'POST', "/transfer/{$id}/apply", ['rows' => []])->assertStatus(403);
    [, $stranger] = settingsScene(TRANSFER_RIGHTS);
    settingsPage($stranger, '/transfer/'.$id)->assertStatus(404);
    settingsApi($stranger, 'GET', "/transfer/{$id}/state")->assertStatus(404);
    settingsApi($stranger, 'POST', "/transfer/{$id}/again", ['row' => null])->assertStatus(404);
    settingsApi($stranger, 'DELETE', "/transfer/{$id}")->assertStatus(404);
});

it('NFR-06: a full file is written and compared quickly', function (): void {
    [, $admin] = settingsTransferScene();
    $keys = array_slice(array_keys(array_filter(app(App\Domain\Translations\ShippedTexts::class)->in('en'), static fn (string $v): bool => ! str_contains($v, ':') && ! str_contains($v, '|') && ! str_contains($v, '<'))), 0, 2000);
    $keys = array_values(array_filter($keys, static fn (string $k): bool => ! App\Domain\Translations\TextRules::isGuarded($k)));
    $started = microtime(true);
    $file = transferFile(static function (array $c) use ($keys): array {
        $c['texts'] = ['en' => array_fill_keys($keys, 'Other words')];

        return $c;
    });
    $written = microtime(true);
    $id = transferOpen($admin, $file);
    expect($written - $started)->toBeLessThan(10.0)->and(microtime(true) - $written)->toBeLessThan(5.0)
        ->and(DB::table('config_transfer_rows')->where('transfer_id', $id)->count())->toBeGreaterThan(count($keys));
});

it('goes in and out from the command line, in the name of an admin of that company', function (): void {
    [$tenant, $admin] = settingsTransferScene();
    $path = tempnam(sys_get_temp_dir(), 'cfg').'.json';
    file_put_contents($path, transferFile(static function (array $c): array {
        $c['settings']['tickets.autoclose.hours'] = 14;

        return $c;
    }));
    $run = static function (array $with) use ($tenant): int {
        app(App\Support\Tenancy\TenantContext::class)->clear();
        $code = Illuminate\Support\Facades\Artisan::call('configuration:file', $with + ['tenant' => $tenant->identifier()]);
        bindTenant($tenant);

        return $code;
    };
    $as = (string) $admin->getAttribute('email');
    expect($run(['what' => 'import', 'file' => $path, '--as' => 'nobody@example.com']))->toBe(2)
        ->and($run(['what' => 'import', 'file' => $path, '--as' => $as]))->toBe(0)->and(app(SettingsRepository::class)->get('tickets.autoclose.hours'))->not->toBe(14)
        ->and($run(['what' => 'import', 'file' => $path, '--as' => $as, '--apply' => true]))->toBe(0)->and(app(SettingsRepository::class)->get('tickets.autoclose.hours'))->toBe(14)
        ->and($run(['what' => 'export', '--as' => $as, '--to' => $path]))->toBe(0)->and(json_decode((string) file_get_contents($path), true)['content']['settings']['tickets.autoclose.hours'])->toBe(14);
    unlink($path);
});
