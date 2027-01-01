<?php

declare(strict_types=1);

use App\Domain\Hours\CalendarWriter;
use App\Domain\Rbac\RoleSeeder;
use App\Domain\Rbac\RoleTemplates;
use App\Domain\Telegram\Direct\TemplateResolver;
use App\Models\Role;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Telegram\BotScene;

/*
|--------------------------------------------------------------------------
| ADR 0080 — what the Messages screen says is what the customer gets
|--------------------------------------------------------------------------
| The company presses the real doors of the screen, the customer writes through the real webhook (BotScene).
| A command is always answered. A message that nobody asked for is off until the company publishes it.
*/

/** The screens of one bot, in the hands of an admin. */
function screenOf(BotScene $scene): Closure
{
    app(RoleSeeder::class)->seed();
    $admin = User::factory()->create(['locale' => 'en']);
    $admin->forceFill(['role_id' => Role::query()->where('name', RoleTemplates::SUPER_ADMIN)->firstOrFail()->identifier(), 'password_set_at' => '2026-01-01T00:00:00Z'])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($admin);

    return function (string $page) use ($admin, $scene): array {
        $props = test()->actingAs($admin, 'staff')->get('https://localhost/admin/telegram/'.$page.'/'.$scene->bot->id)->assertOk()->viewData('page')['props'];
        bindTenant($scene->bot->tenant_id);

        return $props;
    };
}

/** Publish on the Messages screen: [language, key, words]; null takes the company's words away. */
function publishWords(BotScene $scene, Closure $screen, array ...$changes): TestResponse
{
    $now = $screen('templates')['templates'];
    $response = test()->postJson("https://localhost/api/staff/admin/telegram/bots/{$scene->bot->id}/templates", ['changes' => array_map(
        static fn (array $c): array => ['language' => $c[0], 'key' => $c[1], 'body' => $c[2], 'reset' => $c[2] === null, 'seen' => $now[$c[0]][$c[1]]['body']],
        $changes,
    )]);
    bindTenant($scene->bot->tenant_id);

    return $response;
}

it('NOTHING NEW after a deploy: on a bot nobody set up, the three messages that nobody asked for are off, and the page says so', function (): void {
    $scene = BotScene::open('hybrid');
    $screen = screenOf($scene);
    $page = $screen('templates');

    expect($page['switchedKeys'])->toBe(['off_hours', 'resolved_csat', 'redirect']);
    foreach (['en', 'am'] as $language) {
        foreach (TemplateResolver::REQUIRED_KEYS as $key) {
            $words = $page['templates'][$language][$key];
            $on = ! in_array($key, $page['switchedKeys'], true);
            expect($words['on'])->toBe($on, $key)->and($words['own'])->toBeFalse()
                ->and($words['body'])->toBe($on ? $words['shipped'] : null, $key);
        }
    }
    // The proposal stands beside it, and nobody misses a message that is off (§14).
    expect($page['templates']['am']['resolved_csat']['shipped'])->toBe(__('telegram.shipped.resolved_csat', [], 'am'))
        ->and($page['missing'])->toBe(['en' => [], 'am' => []]);

    $scene->says('My money is gone');
    $scene->resolve(Ticket::query()->sole());
    expect($scene->sent())->toHaveCount(1)->and(DB::table('surveys')->count())->toBe(0);
});

it('the words that the page shows for "a person takes over" are the words that go out, before the company writes any and after', function (): void {
    $scene = BotScene::open('direct');
    $screen = screenOf($scene);
    $shown = $screen('templates')['templates']['en']['handoff'];
    $wait = app(App\Domain\Routing\Estimator\QueueWaitVariable::class)->forConversation((string) Str::uuid7(), 'en');
    $scene->says('/human');
    expect($scene->sentTexts()[0])->toEndWith(str_replace('{{queue_wait}}', $wait, $shown['body']));

    $scene->resolve(Ticket::query()->sole());
    publishWords($scene, $screen, ['en', 'handoff', 'A person is coming, {{first_name}}.'])->assertOk();
    $scene->says('/human');
    expect(collect($scene->sentTexts())->last())->toBe('A person is coming, Fixture.');
});

it('Doc 12 FR-25: publishing the shipped survey words as they are switches the survey on, in both languages; taking them away switches it off', function (): void {
    $scene = BotScene::open('direct');
    $screen = screenOf($scene);
    $proposal = $screen('templates')['templates']['en']['resolved_csat']['shipped'];

    publishWords($scene, $screen, ['en', 'resolved_csat', $proposal])->assertOk();
    $page = $screen('templates')['templates'];
    expect($page['en']['resolved_csat'])->toMatchArray(['on' => true, 'own' => true, 'body' => $proposal])
        ->and($page['am']['resolved_csat'])->toMatchArray(['on' => true, 'own' => false, 'body' => __('telegram.shipped.resolved_csat', [], 'am')])
        ->and(json_decode((string) DB::table('audit_log')->where('action_key', 'telegram.templates_published')->value('payload'), true)['changes'])->toHaveCount(2);

    $scene->says('ገንዘቤ አልደረሰም');
    $scene->resolve(Ticket::query()->sole());
    expect(collect($scene->sentTexts())->last())->toStartWith(__('telegram.shipped.resolved_csat', [], 'am'))->and(DB::table('surveys')->count())->toBe(1);

    publishWords($scene, $screen, ['en', 'resolved_csat', null])->assertOk();
    $scene->says('My money is gone', chat: 900000895);   // another customer: no cooldown in the way
    $sent = count($scene->sent());
    $scene->resolve(Ticket::query()->where('conversation_id', $scene->conversation(900000895)->identifier())->sole());
    expect($scene->sent())->toHaveCount($sent)->and(DB::table('surveys')->count())->toBe(1)
        ->and($screen('templates')['templates']['am']['resolved_csat']['body'])->toBeNull();
});

it('one press may switch a message on in both languages: the second change is no conflict with the first', function (): void {
    $scene = BotScene::open('direct');
    $screen = screenOf($scene);
    publishWords($scene, $screen, ['en', 'off_hours', 'Closed.'], ['am', 'off_hours', 'ዝግ ነው።'])->assertOk()->assertJsonPath('changed', 2);

    // But a page from before that press may not write over it (EC-06).
    test()->postJson("https://localhost/api/staff/admin/telegram/bots/{$scene->bot->id}/templates",
        ['changes' => [['language' => 'am', 'key' => 'off_hours', 'body' => 'Mine', 'seen' => null]]])->assertStatus(409);
});

it('Doc 12 FR-13: closed at night, the customer hears the off-hours words only once the company has published them', function (): void {
    $scene = BotScene::open('direct');
    $screen = screenOf($scene);
    $now = DB::selectOne("SELECT extract(isodow FROM clock_timestamp() + interval '3 days')::int AS day")->day;
    app(CalendarWriter::class)->create('Fixture closed', 'Africa/Addis_Ababa', [$now => [['open' => '03:00', 'close' => '03:01']]], (string) Str::uuid7(), isTenantDefault: true);

    $scene->says('/human');
    expect($scene->sentTexts()[0])->not->toContain('closed');
    $scene->resolve(Ticket::query()->sole());

    publishWords($scene, $screen, ['en', 'off_hours', $screen('templates')['templates']['en']['off_hours']['shipped']])->assertOk();
    $scene->says('/human');
    expect(collect($scene->sentTexts())->last())->toBe(__('telegram.shipped.off_hours', [], 'en'));
});

it('FR-05/BR-06: a connected account alone redirects nobody; the published redirect does, and when it is taken away the team has the messages again', function (): void {
    $scene = BotScene::open('business');
    DB::table('telegram_business_connections')->update(['account_username' => 'fixture_support']);
    $screen = screenOf($scene);
    $redirect = $screen('templates')['templates']['en']['redirect'];
    expect($redirect)->toMatchArray(['on' => false, 'body' => null])->and($redirect['shipped'])->toContain('t.me/fixture_support');
    $scene->says('Where is my money?', chat: 900000891);
    expect(Ticket::query()->count())->toBe(1);

    publishWords($scene, $screen, ['en', 'redirect', $redirect['shipped']])->assertOk();
    $scene->says('Where is my money?', chat: 900000892);
    expect(collect($scene->sentTexts())->last())->toBe($redirect['shipped'])->and(Ticket::query()->count())->toBe(1);

    publishWords($scene, $screen, ['en', 'redirect', null])->assertOk();
    $scene->says('Where is my money?', chat: 900000893);
    expect(Ticket::query()->count())->toBe(2);
});

it('FR-27/AC-08: what the menu screen publishes is what the customer presses, and the preview shows the bot\'s own lines', function (bool $business): void {
    $scene = BotScene::open('hybrid');
    $screen = screenOf($scene);
    $address = 'https://fixture.example/ሕጎች?a=1';
    $page = $screen('menu');
    test()->postJson("https://localhost/api/staff/admin/telegram/bots/{$scene->bot->id}/menu/publish", ['seen' => $page['menu']['seen'], 'rows' => [
        ['buttons' => [
            ['label' => 'Rules', 'label_am' => 'ሕጎች', 'target' => ['type' => 'url', 'ref' => $address]],
            ['label' => 'A person', 'label_am' => null, 'target' => ['type' => 'human_handoff', 'ref' => null]],
        ]],
    ]])->assertCreated();
    bindTenant($scene->bot->tenant_id);

    $scene->says('/menu', business: $business);
    $menu = $scene->sent()[0];
    $lines = $page['botLines']['en'];
    if ($business) {
        expect($menu['text'])->toBe($lines['above']."\n\n1. Rules\n2. A person\n\n".$lines['below'])->and($menu)->not->toHaveKey('reply_markup');
    } else {
        expect($menu['text'])->toBe($lines['above'])->and($menu['reply_markup']['keyboard'])->toBe([[['text' => 'Rules'], ['text' => 'A person']]]);
    }

    $scene->says($business ? '1' : 'ሕጎች', business: $business);
    expect($scene->sentTexts()[1])->toContain($address);
    $scene->says($business ? '/menu' : 'A person', business: $business);
    $business ? $scene->says('2', business: true) : null;
    expect(Ticket::query()->count())->toBe(1);
})->with([false, true]);

it('FR-23: the agent reads the company\'s words in the closed composer with the customer\'s name in them, and otherwise the platform\'s line that the page shows', function (): void {
    $scene = BotScene::open('business');
    $screen = screenOf($scene);
    $shown = $screen('templates')['templates']['en']['window_guidance'];
    expect($shown)->toMatchArray(['on' => true, 'body' => __('inbox.composer.expired_hint', [], 'en')]);
    $scene->says('Hello', business: true);
    $thread = 'https://localhost/inbox/thread/'.$scene->conversation()->identifier();
    expect(test()->getJson($thread)->assertOk()->json('conversation.window_guidance'))->toBeNull();
    bindTenant($scene->bot->tenant_id);

    publishWords($scene, $screen, ['en', 'window_guidance', 'Wait until {{first_name}} writes again.'])->assertOk();
    expect(test()->getJson($thread)->assertOk()->json('conversation.window_guidance'))->toBe('Wait until Fixture writes again.');
});
