<?php

declare(strict_types=1);

use App\Domain\Rbac\RoleSeeder;
use App\Domain\Rbac\RoleTemplates;
use App\Domain\Telegram\Direct\CommandHandler;
use App\Domain\Telegram\Direct\MenuDesigner;
use App\Domain\Telegram\Direct\TemplateResolver;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
|--------------------------------------------------------------------------
| Doc 05 FR-27/FR-28 — the menu designer and the bot messages, THROUGH THE DOORS THE SCREENS PRESS
|--------------------------------------------------------------------------
*/

/** @return array{tenant: Tenant, admin: User, bot: string} */
function telegramDesignerScene(string $mode = 'direct', string $role = RoleTemplates::SUPER_ADMIN, string $locale = 'en'): array
{
    $tenant = createTenant();
    app(RoleSeeder::class)->seed();
    $admin = User::factory()->create(['locale' => $locale, 'name' => 'Fixture Admin']);
    $admin->forceFill(['role_id' => Role::query()->where('name', $role)->firstOrFail()->identifier(), 'password_set_at' => '2026-01-01T00:00:00Z'])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($admin);
    activateTenant($tenant);
    bindTenant($tenant);

    return ['tenant' => $tenant, 'admin' => $admin, 'bot' => designerBot($tenant, 'fixture_menu_bot', $mode)];
}

function designerBot(Tenant $tenant, string $username, string $mode = 'direct', string $status = 'active'): string
{
    $id = (string) Str::uuid7();
    DB::table('telegram_bots')->insert([
        'id' => $id, 'tenant_id' => $tenant->identifier(), 'telegram_bot_id' => random_int(1_000_000_000, 9_999_999_999),
        'username' => $username, 'display_name' => 'Fixture Menu Bot', 'mode' => $mode, 'status' => $status,
    ]);

    return $id;
}

/** @param array{tenant: Tenant, admin: User, bot: string} $s */
function designerDoor(array $s, string $method, string $path, array $body = [], ?string $bot = null): TestResponse
{
    $response = test()->actingAs($s['admin'], 'staff')->json($method, 'https://localhost/api/staff/admin/telegram/bots/'.($bot ?? $s['bot']).'/'.$path, $body);
    bindTenant($s['tenant']);

    return $response;
}

/** @param array{tenant: Tenant, admin: User, bot: string} $s */
function designerPage(array $s, string $path): array
{
    $props = test()->actingAs($s['admin'], 'staff')->get('https://localhost/admin/telegram/'.$path)->assertOk()->viewData('page')['props'];
    bindTenant($s['tenant']);

    return $props;
}

/** @return array{label: string, label_am: string|null, target: array{type: string, ref: string|null}|null} */
function menuButton(string $label, ?string $am = null, string $type = 'human_handoff', ?string $ref = null): array
{
    return ['label' => $label, 'label_am' => $am, 'target' => ['type' => $type, 'ref' => $ref]];
}

/** @param list<array<string, mixed>> ...$rows */
function menuRows(array ...$rows): array
{
    return array_map(static fn (array $buttons): array => ['buttons' => $buttons], $rows);
}

/** @param array{tenant: Tenant, admin: User, bot: string} $s */
function publishMenu(array $s, array $rows, ?string $note = null): TestResponse
{
    return designerDoor($s, 'POST', 'menu/publish', ['rows' => $rows, 'seen' => designerPage($s, 'menu')['menu']['seen'], 'note' => $note]);
}

/** What the bot reads (MenuDesigner::activeDefinition), for this bot's one menu. */
function liveMenu(string $bot): ?array
{
    $id = DB::table('telegram_menus')->where('bot_id', $bot)->value('id');

    return is_string($id) ? app(MenuDesigner::class)->activeDefinition($id) : null;
}

/** @return list<string> */
function liveLabels(string $bot): array
{
    return array_merge(...array_map(static fn (array $row): array => array_column($row['buttons'], 'label'), liveMenu($bot) ?? []));
}

/** @return list<array{action_key: string, actor_id: string|null, payload: array<string, mixed>}> */
function designerTrail(): array
{
    return DB::table('audit_log')->where('action_key', 'like', 'telegram.%')->orderBy('id')->get(['action_key', 'actor_id', 'payload'])
        ->map(static fn (object $row): array => ['action_key' => $row->action_key, 'actor_id' => $row->actor_id, 'payload' => json_decode($row->payload, true)])->all();
}

/** @return array{language: string, key: string, body: string|null, seen: string|null} */
function wording(array $page, string $language, string $key, ?string $body): array
{
    return ['language' => $language, 'key' => $key, 'body' => $body, 'seen' => $page['templates'][$language][$key]['body']];
}

// ── The menu ─────────────────────────────────────────────────────────────────

it('FR-27: a draft is kept and customers see nothing of it; Publish makes exactly those rows live, once, with a version, a name and an audit row', function (): void {
    $s = telegramDesignerScene();
    $rows = menuRows([menuButton('Talk to a person', 'ሰው ማነጋገር'), menuButton('Ask the assistant', null, 'ai_chat')], [menuButton('Rules', 'ሕጎች', 'url', 'https://fixture.example/rules')]);

    $empty = designerPage($s, 'menu')['menu'];
    expect($empty)->toMatchArray(['rows' => [], 'has_draft' => false, 'versions' => []]);

    designerDoor($s, 'PUT', 'menu/draft', ['rows' => $rows, 'seen' => $empty['seen']])->assertOk();
    $page = designerPage($s, 'menu')['menu'];
    expect($page['has_draft'])->toBeTrue()
        ->and($page['rows'][0]['buttons'][1])->toBe(menuButton('Ask the assistant', null, 'ai_chat'))
        ->and($page['live'])->toBe([])->and(liveMenu($s['bot']))->toBeNull('a draft must not reach a customer');

    publishMenu($s, $page['rows'], 'Ramadan promo')->assertCreated()->assertJsonPath('version', 1);

    $live = liveMenu($s['bot']);
    expect(array_column($live, 'row'))->toBe([1, 2])
        ->and($live[0]['buttons'][0])->toMatchArray(['label' => 'Talk to a person', 'label_am' => 'ሰው ማነጋገር'])
        ->and(array_keys($live[0]['buttons'][0]))->toEqualCanonicalizing(['label', 'label_am', 'target_key']);   // the shape the bot reads
    // SEC-05: the live menu holds keys only; the table says what each one opens.
    $targets = DB::table('telegram_flow_targets')->where('bot_id', $s['bot'])->pluck('target_type', 'key')->all();
    expect($targets[$live[0]['buttons'][0]['target_key']])->toBe('human_handoff')
        ->and($targets[$live[0]['buttons'][1]['target_key']])->toBe('ai_chat')
        ->and($targets[$live[1]['buttons'][0]['target_key']])->toBe('url')
        ->and(json_encode($live))->not->toContain('fixture.example');

    $page = designerPage($s, 'menu')['menu'];
    expect($page['has_draft'])->toBeFalse()
        ->and($page['versions'])->toHaveCount(1)
        ->and($page['versions'][0])->toMatchArray(['version' => 1, 'note' => 'Ramadan promo', 'by' => 'Fixture Admin', 'buttons' => 3, 'live' => true]);

    $trail = designerTrail();
    expect(array_column($trail, 'action_key'))->toBe(['telegram.menu_draft_saved', 'telegram.menu_published'])
        ->and($trail[1]['actor_id'])->toBe($s['admin']->identifier())
        ->and($trail[1]['payload'])->toMatchArray(['route' => 'telegram.menu.publish', 'username' => 'fixture_menu_bot', 'version' => 1, 'note' => 'Ramadan promo']);
});

it('FR-27/NFR-05: Restore brings an earlier version back at once, with the targets it had then, and keeps a draft', function (): void {
    $s = telegramDesignerScene();
    publishMenu($s, menuRows([menuButton('Old', null, 'url', 'https://fixture.example/old')]))->assertCreated();
    $old = liveMenu($s['bot']);   // a customer reads it, so it is cached
    publishMenu($s, menuRows([menuButton('New', null, 'url', 'https://fixture.example/new')]))->assertCreated();
    expect(liveLabels($s['bot']))->toBe(['New'], 'the cached old menu must not outlive the publish');

    designerDoor($s, 'PUT', 'menu/draft', ['rows' => menuRows([menuButton('Old', null, 'ai_chat')]), 'seen' => designerPage($s, 'menu')['menu']['seen']])->assertOk();
    designerDoor($s, 'POST', 'menu/restore', ['version' => 1, 'seen' => designerPage($s, 'menu')['menu']['seen']])->assertOk();

    expect(liveMenu($s['bot']))->toBe($old);
    $key = $old[0]['buttons'][0]['target_key'];
    expect(DB::table('telegram_flow_targets')->where('bot_id', $s['bot'])->where('key', $key)->value('target_ref'))
        ->toBe('https://fixture.example/old', 'the draft gave the button of the same name another target; the old version must not follow it');

    $page = designerPage($s, 'menu')['menu'];
    expect($page['has_draft'])->toBeTrue()->and($page['rows'][0]['buttons'][0]['target']['type'])->toBe('ai_chat')
        ->and(array_column($page['versions'], 'live', 'version'))->toBe([2 => false, 1 => true])
        ->and(collect(designerTrail())->last()['action_key'])->toBe('telegram.menu_restored');

    designerDoor($s, 'POST', 'menu/restore', ['version' => 9, 'seen' => $page['seen']])->assertStatus(422);
    expect(liveMenu($s['bot']))->toBe($old);
});

it('NFR-05: a menu that a reader puts back into the cache after the publish is gone within ten seconds', function (): void {
    $s = telegramDesignerScene();
    publishMenu($s, menuRows([menuButton('One')]))->assertCreated();
    liveMenu($s['bot']);
    $id = DB::table('telegram_menus')->where('bot_id', $s['bot'])->value('id');
    $ttl = app('redis')->connection('volatile')->command('ttl', [sprintf('t:%s:tg-menu:%s', $s['tenant']->identifier(), $id)]);

    expect($ttl)->toBeGreaterThan(0)->toBeLessThanOrEqual(10);
});

it('FR-27: the server refuses what the limits and the five targets forbid, says why in the reader\'s language, and changes nothing', function (string $locale): void {
    $s = telegramDesignerScene(locale: $locale);
    $many = fn (int $count): array => array_map(fn (int $i): array => menuButton('B'.$i), range(1, $count));
    $cases = [
        'menu_row_full' => [menuRows($many(4)), ['row' => 1, 'max' => 3], true],
        'menu_too_many' => [array_map(fn (array $b): array => ['buttons' => $b], array_chunk($many(13), 3)), ['max' => 12], true],
        'menu_label_long' => [menuRows([menuButton(str_repeat('x', 65))]), ['label' => str_repeat('x', 20).'…', 'max' => 64], true],
        'menu_empty' => [menuRows([]), [], false],
        'menu_label_missing' => [menuRows([menuButton('  ')]), ['row' => 1], false],
        'menu_label_twice' => [menuRows([menuButton('Help', 'እርዳታ'), menuButton('help', 'ሌላ')]), ['label' => 'help'], false],
        'menu_target_missing' => [menuRows([['label' => 'Loose', 'label_am' => null, 'target' => null]]), ['label' => 'Loose'], false],
        'menu_target_gone' => [menuRows([menuButton('Form', null, 'form', (string) Str::uuid7())]), ['label' => 'Form'], false],
        'menu_url' => [menuRows([menuButton('Link', null, 'url', 'http://fixture.example')]), ['label' => 'Link'], false],
    ];
    foreach ($cases as $reason => [$rows, $values, $forDraftsToo]) {
        $words = trans('telegram.error.'.$reason, $values, $locale);
        expect($words)->not->toContain('telegram.error');
        publishMenu($s, $rows)->assertStatus(422)->assertJsonPath('errors.rows.0', $words);
        $draft = designerDoor($s, 'PUT', 'menu/draft', ['rows' => $rows, 'seen' => designerPage($s, 'menu')['menu']['seen']]);
        $draft->assertStatus($forDraftsToo ? 422 : 200);
        DB::table('telegram_menus')->update(['draft' => null]);
    }
    foreach (['javascript:alert(1)', 'https://', 'https://user:pw@fixture.example', 'https://fixture example.com', '//fixture.example'] as $url) {
        publishMenu($s, menuRows([menuButton('Link', null, 'url', $url)]))->assertStatus(422);
    }

    expect(DB::table('telegram_menu_versions')->count())->toBe(0)
        ->and(DB::table('telegram_flow_targets')->count())->toBe(0)
        ->and(liveMenu($s['bot']))->toBeNull();

    publishMenu($s, array_map(fn (array $b): array => ['buttons' => $b], array_chunk($many(12), 3)))->assertCreated();
})->with(['en', 'am']);

it('FR-27: a label that falls back to English must not read like another Amharic label', function (): void {
    $s = telegramDesignerScene();
    publishMenu($s, menuRows([menuButton('Rules', 'Bonus'), menuButton('Bonus')]))->assertStatus(422)
        ->assertJsonPath('errors.rows.0', __('telegram.error.menu_label_twice', ['label' => 'Bonus']));
});

it('FR-27: an Amharic label must not read like the English label of another button: a pressed text has to mean one button', function (): void {
    $s = telegramDesignerScene();
    $said = fn (string $label): string => __('telegram.error.menu_label_twice', ['label' => $label]);
    publishMenu($s, menuRows([menuButton('Bonus', 'ጉርሻ'), menuButton('Promo', 'bonus')]))->assertStatus(422)->assertJsonPath('errors.rows.0', $said('bonus'));
    publishMenu($s, menuRows([menuButton('SMS', 'SMS'), menuButton('Promo', 'ጉርሻ')]))->assertCreated();   // one button, one text in both
});

it('EC-06: a page that shows an older menu saves, publishes and restores nothing', function (): void {
    $s = telegramDesignerScene();
    publishMenu($s, menuRows([menuButton('First')]))->assertCreated();
    $stale = designerPage($s, 'menu')['menu']['seen'];
    designerDoor($s, 'PUT', 'menu/draft', ['rows' => menuRows([menuButton('A colleague')]), 'seen' => $stale])->assertOk();

    foreach ([['PUT', 'menu/draft', ['rows' => menuRows([menuButton('Mine')])]], ['POST', 'menu/publish', ['rows' => menuRows([menuButton('Mine')])]], ['POST', 'menu/restore', ['version' => 1]]] as [$method, $path, $body]) {
        designerDoor($s, $method, $path, $body + ['seen' => $stale])->assertStatus(409)
            ->assertJsonPath('code', 'telegram_save_conflict')->assertJsonPath('detail', __('telegram.error.changed_meanwhile'));
    }
    expect(liveLabels($s['bot']))->toBe(['First'])
        ->and(designerPage($s, 'menu')['menu']['rows'][0]['buttons'][0]['label'])->toBe('A colleague');
});

it('FR-27: every bot has its own menu and its own page; a company without a bot gets the empty state', function (): void {
    $s = telegramDesignerScene();
    $second = designerBot($s['tenant'], 'fixture_second_bot', 'business');
    publishMenu($s, menuRows([menuButton('Only here')]))->assertCreated();

    expect(designerPage($s, 'menu')['bot']['username'])->toBe('fixture_menu_bot')
        ->and(designerPage($s, 'menu/'.$second)['bot'])->toMatchArray(['username' => 'fixture_second_bot', 'mode' => 'business'])
        ->and(designerPage($s, 'menu/'.$second)['menu']['rows'])->toBe([])
        ->and(designerPage($s, 'menu/'.$second)['bots'])->toHaveCount(2)
        ->and(liveMenu($second))->toBeNull();

    DB::table('telegram_bots')->update(['status' => 'archived']);
    foreach (['menu', 'templates', 'health', 'reply-window'] as $page) {
        $props = designerPage($s, $page);
        expect($props['shared']['none_title'])->toBe(__('telegram.ui.shared.none_title'))->and($props['bots'])->toBe([]);
    }
    expect(designerPage($s, 'menu')['bot'])->toBeNull();
});

it('FR-27: the buttons offer the topics, articles and forms that are live, and the form page names the menu that opens it (Doc 12 FR-22)', function (): void {
    $s = telegramDesignerScene();
    $form = (string) Str::uuid7();
    $version = (string) Str::uuid7();
    DB::table('forms')->insert(['id' => $form, 'tenant_id' => $s['tenant']->identifier(), 'name' => 'Withdrawal check']);
    DB::table('form_versions')->insert(['id' => $version, 'tenant_id' => $s['tenant']->identifier(), 'form_id' => $form, 'version' => 1, 'schema' => '{}', 'published_by' => $s['admin']->identifier()]);
    DB::table('forms')->where('id', $form)->update(['current_version_id' => $version]);
    DB::table('forms')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $s['tenant']->identifier(), 'name' => 'Never published']);

    $page = designerPage($s, 'menu');
    expect(array_column($page['options']['form'], 'name'))->toBe(['Withdrawal check'])
        ->and($page['suggestions'])->not->toBeEmpty();
    // E06: what "Start from suggestions" puts on the page can be published as it is.
    publishMenu($s, $page['suggestions'])->assertCreated();
    expect(app(App\Domain\Forms\UsageBanner::class)->forForm($form)['bot_menus'])->toBe([]);

    publishMenu($s, menuRows([menuButton('Check it', null, 'form', $form)]))->assertCreated();
    expect(array_column(app(App\Domain\Forms\UsageBanner::class)->forForm($form)['bot_menus'], 'name'))->toBe(['fixture_menu_bot (en)']);
});

// ── The messages ─────────────────────────────────────────────────────────────

it('FR-28: a new bot has words in both languages; an edited message is sent from the next one on, marked, audited, and can go back', function (): void {
    $s = telegramDesignerScene();
    $render = fn (string $language): ?string => app(TemplateResolver::class)->render($s['bot'], $language, 'greeting', ['first_name' => 'Sam']);
    expect($render('en'))->toBe('Hello Sam. How can we help you today?')->and($render('am'))->toContain('Sam');

    $page = designerPage($s, 'templates');
    expect($page['templates']['en']['greeting'])->toMatchArray(['edited' => false, 'shipped' => __('telegram.shipped.greeting')]);

    designerDoor($s, 'POST', 'templates', ['changes' => [
        wording($page, 'en', 'greeting', 'Welcome {{first_name}}! Wait: {{ queue_wait }}.'),
        wording($page, 'am', 'greeting', 'እንኳን ደህና መጡ {{first_name}}!'),
    ]])->assertOk()->assertJsonPath('changed', 2);
    expect(app(TemplateResolver::class)->render($s['bot'], 'en', 'greeting', ['first_name' => 'Sam', 'queue_wait' => 'about 5 minutes']))->toBe('Welcome Sam! Wait: about 5 minutes.');

    $page = designerPage($s, 'templates');
    expect($page['templates']['en']['greeting'])->toMatchArray(['edited' => true, 'by' => 'Fixture Admin', 'shipped' => __('telegram.shipped.greeting')])
        ->and($page['templates']['en']['handoff']['edited'])->toBeFalse();
    $trail = collect(designerTrail())->last();
    expect($trail['action_key'])->toBe('telegram.templates_published')->and($trail['payload']['changes'][0])->toEqual([
        'language' => 'en', 'template_key' => 'greeting', 'old' => __('telegram.shipped.greeting'), 'new' => 'Welcome {{first_name}}! Wait: {{ queue_wait }}.',
    ]);

    designerDoor($s, 'POST', 'templates', ['changes' => [['reset' => true] + wording($page, 'en', 'greeting', null)]])->assertOk();
    expect($render('en'))->toBe('Hello Sam. How can we help you today?')
        ->and(designerPage($s, 'templates')['templates']['en']['greeting']['edited'])->toBeFalse()
        ->and(DB::table('telegram_templates')->where('language', 'en')->count())->toBe(0);
});

it('FR-28: braces the bot cannot fill, an empty text and a text beyond Telegram\'s limit are refused, and then nothing of the press is saved', function (string $body, string $reason, array $values): void {
    $s = telegramDesignerScene();
    $page = designerPage($s, 'templates');
    designerDoor($s, 'POST', 'templates', ['changes' => [wording($page, 'en', 'handoff', 'A good one'), wording($page, 'am', 'greeting', $body)]])
        ->assertStatus(422)->assertJsonPath('detail', __('telegram.error.'.$reason, $values));
    expect(DB::table('telegram_templates')->count())->toBe(0);
})->with([
    'unknown variable' => ['Hello {{player_name}}', 'template_variable', ['variable' => '{{player_name}}']],
    'two words' => ['Hello {{first name}}', 'template_variable', ['variable' => '{{first name}}']],
    'never closed' => ['Hello {{first_name', 'template_variable', ['variable' => '{{first_name']],
    'empty' => ['   ', 'template_empty', []],
    'too long' => [fn (): string => str_repeat('a', 4097), 'template_long', ['max' => 4096]],
    'too long once the name is in it' => [fn (): string => str_repeat('a', 4050).'{{first_name}}', 'template_long', ['max' => 4096]],
]);

it('FR-05/BR-06: the redirect always leads to an account a player can tap', function (string $body, bool $allowed): void {
    $s = telegramDesignerScene('business');
    $response = designerDoor($s, 'POST', 'templates', ['changes' => [wording(designerPage($s, 'templates'), 'en', 'redirect', $body)]]);
    $allowed ? $response->assertOk() : $response->assertStatus(422)->assertJsonPath('detail', __('telegram.error.template_dead_end'));
})->with([
    ['Please write to @BrandSupport', true],
    ['Please write to t.me/BrandSupport', true],
    ['Please write to our support account.', false],
    ['Please write to help@brand.example', false],
    ['Please write to [our account](support)', false],
    ['Please write to @fixture_menu_bot', false],
    ['Please write to https://t.me/fixture_menu_bot', false],
]);

it('BR-06/§14: without a support account a business bot has no redirect and offers no language; the account brings the shipped text; resetting to nothing is refused', function (): void {
    $s = telegramDesignerScene('business');
    $page = designerPage($s, 'templates');
    expect($page['templates']['en']['redirect'])->toMatchArray(['body' => null, 'shipped' => null])
        ->and($page['missing'])->toBe(['en' => ['redirect'], 'am' => ['redirect']])
        ->and(app(CommandHandler::class)->availableLanguages($s['bot']))->toBe([]);

    designerDoor($s, 'POST', 'templates', ['changes' => [wording($page, 'en', 'redirect', 'Write to @BrandSupport')]])->assertOk();
    expect(app(CommandHandler::class)->availableLanguages($s['bot']))->toBe(['en'])
        ->and(designerPage($s, 'templates')['missing'])->toBe(['en' => [], 'am' => ['redirect']]);
    designerDoor($s, 'POST', 'templates', ['changes' => [['reset' => true] + wording(designerPage($s, 'templates'), 'en', 'redirect', null)]])->assertStatus(422);

    DB::table('telegram_business_connections')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $s['tenant']->identifier(), 'bot_id' => $s['bot'], 'connection_id' => 'conn-r',
        'account_user_id' => 700, 'account_name' => 'Fixture', 'account_username' => 'fixture_support', 'user_chat_id' => 700, 'state' => 'active', 'can_reply' => true,
    ]);
    expect(app(App\Domain\Telegram\ModePolicy::class)->redirectReply($s['bot'], 'am'))->toContain('t.me/fixture_support')
        ->and(app(CommandHandler::class)->availableLanguages($s['bot']))->toBe(['en', 'am']);
});

it('EC-06: a message that a colleague changed meanwhile is not overwritten', function (): void {
    $s = telegramDesignerScene();
    $stale = designerPage($s, 'templates');
    designerDoor($s, 'POST', 'templates', ['changes' => [wording($stale, 'en', 'greeting', 'Theirs')]])->assertOk();
    designerDoor($s, 'POST', 'templates', ['changes' => [wording($stale, 'en', 'handoff', 'Mine too'), wording($stale, 'en', 'greeting', 'Mine')]])
        ->assertStatus(409)->assertJsonPath('code', 'telegram_save_conflict');
    expect(DB::table('telegram_templates')->pluck('body')->all())->toBe(['Theirs']);
});

// ── What a browser never sends, and somebody else may ────────────────────────

it('a character the database cannot hold is left out, and a version number beyond its size is refused: neither is a 500', function (): void {
    $s = telegramDesignerScene();
    $nul = "A\u{0000}B";
    publishMenu($s, menuRows([menuButton($nul, $nul, 'url', 'https://fixture.example/a')]), $nul)->assertCreated();
    expect(liveMenu($s['bot'])[0]['buttons'][0])->toMatchArray(['label' => 'AB', 'label_am' => 'AB'])
        ->and(DB::table('telegram_menu_versions')->value('note'))->toBe('AB');
    designerDoor($s, 'PUT', 'menu/draft', ['rows' => menuRows([menuButton('Link', null, 'url', 'https://fixture.example/'.$nul)]), 'seen' => designerPage($s, 'menu')['menu']['seen']])->assertOk();

    designerDoor($s, 'POST', 'menu/restore', ['version' => 9_999_999_999, 'seen' => designerPage($s, 'menu')['menu']['seen']])->assertStatus(422);

    designerDoor($s, 'POST', 'templates', ['changes' => [wording(designerPage($s, 'templates'), 'en', 'greeting', 'Hello'.$nul)]])->assertOk();
    expect(DB::table('telegram_templates')->value('body'))->toBe('HelloAB');
});

// ── Who may, and whose ───────────────────────────────────────────────────────

const DESIGNER_DOORS = [
    ['PUT', 'menu/draft', ['rows' => [], 'seen' => 'x']],
    ['POST', 'menu/publish', ['rows' => [['buttons' => [['label' => 'A', 'target' => ['type' => 'ai_chat']]]]], 'seen' => 'x']],
    ['POST', 'menu/restore', ['version' => 1, 'seen' => 'x']],
    ['POST', 'templates', ['changes' => [['language' => 'en', 'key' => 'greeting', 'body' => 'x', 'seen' => null]]]],
];

it('Doc 03: none of the doors and pages opens without telegram.bots.manage', function (): void {
    $s = telegramDesignerScene(role: 'Read Only');
    foreach (DESIGNER_DOORS as [$method, $path, $body]) {
        designerDoor($s, $method, $path, $body)->assertForbidden();
    }
    foreach (['menu', 'templates', 'reply-window'] as $page) {
        test()->actingAs($s['admin'], 'staff')->get('https://localhost/admin/telegram/'.$page)->assertForbidden();
        bindTenant($s['tenant']);
    }
    // They may look at the bots and the health page, so those are their only tabs.
    expect(array_column(designerPage($s, 'bots')['tabs'], 'key'))->toBe(['bots', 'health']);
});

it('C-10: another company\'s bot, an archived bot and a malformed id are not found, by every door and page', function (): void {
    $other = telegramDesignerScene();
    $s = telegramDesignerScene();
    $archived = designerBot($s['tenant'], 'fixture_old_bot', 'direct', 'archived');
    foreach ([$other['bot'], $archived, 'not-an-id'] as $id) {
        foreach (DESIGNER_DOORS as [$method, $path, $body]) {
            designerDoor($s, $method, $path, $body, $id)->assertNotFound();
        }
        foreach (['menu/', 'templates/'] as $page) {
            test()->actingAs($s['admin'], 'staff')->get('https://localhost/admin/telegram/'.$page.$id)->assertNotFound();
            bindTenant($s['tenant']);
        }
    }
    expect(DB::table('telegram_menus')->count())->toBe(0)->and(DB::table('telegram_templates')->count())->toBe(0);
});

it('C-08: every sentence of these screens exists in English and in Amharic, with the same placeholders', function (): void {
    $flat = fn (string $locale): array => Illuminate\Support\Arr::dot(['ui' => trans('telegram.ui', [], $locale), 'error' => trans('telegram.error', [], $locale), 'shipped' => trans('telegram.shipped', [], $locale)]);
    $names = function (string $text): array {
        preg_match_all('/(?<![\w])[:](?=[a-z])[a-z]+|\{\{\w+\}\}/', $text, $m);
        $found = array_unique($m[0]);
        sort($found);

        return $found;
    };
    $en = $flat('en');
    $am = $flat('am');
    expect(array_keys($am))->toEqualCanonicalizing(array_keys($en));
    foreach ($en as $key => $text) {
        expect(trim($am[$key]))->not->toBe('', $key);
        if (! str_starts_with($key, 'ui.health.') || ! str_contains($text, ':count')) {   // "…:countቱን…": the Amharic article is written onto the number
            expect($names($am[$key]))->toBe($names($text), $key);
        }
    }
});
