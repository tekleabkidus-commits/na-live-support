<?php

declare(strict_types=1);

use App\Domain\Telegram\Direct\CallbackNonce;
use App\Models\Message;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\Telegram\BotScene;

require_once __DIR__.'/../Kb/KbSceneHelpers.php';

/*
|--------------------------------------------------------------------------
| Doc 05 FR-14/FR-27, Doc 10 FR-19 — the menu, its targets, and the buttons, as the customer meets them
|--------------------------------------------------------------------------
*/

/** One menu with a button for each kind of target. */
function menuOfTargets(BotScene $scene): BotScene
{
    $scene->menu([
        ['row' => 1, 'buttons' => [['label' => 'Articles', 'label_am' => 'ጽሑፎች', 'target_key' => 'articles'], ['label' => 'Ask the assistant', 'target_key' => 'chat']]],
        ['row' => 2, 'buttons' => [['label' => 'Our rules', 'target_key' => 'rules'], ['label' => 'Talk to us', 'target_key' => 'person']]],
        ['row' => 3, 'buttons' => [['label' => 'Unbound', 'target_key' => 'nobody']]],
    ]);

    return $scene->target('chat', 'ai_chat')->target('rules', 'url', 'https://rules.fixture.example/en')->target('person', 'human_handoff');
}

/** @return array{tenant: mixed, tenant_id: string, admin: App\Models\User, category_id: string, articles: list<array{article_id: string, variant_id: string}>} */
function articlesOf(BotScene $scene): array
{
    $tenant = App\Models\Tenant::query()->findOrFail($scene->bot->tenant_id);
    $admin = kbActor(['kb.categories.manage', 'kb.articles.create', 'kb.articles.edit', 'kb.articles.publish', 'kb.view_internal'], 'bot menu');
    $category = test()->actingAs($admin, 'staff')->postJson('https://localhost/admin/kb/categories', ['name' => ['en' => 'Payments', 'am' => 'ክፍያዎች'], 'slug' => 'payments', 'ai_usable' => true])->assertStatus(201)->json('id');
    bindTenant($tenant);
    $s = ['tenant' => $tenant, 'tenant_id' => $scene->bot->tenant_id, 'admin' => $admin, 'category_id' => $category, 'articles' => []];
    foreach (['Deposits', 'Withdrawals'] as $title) {
        $s['articles'][] = $article = kbArticle($s, $title);
        if ($title === 'Withdrawals') {
            DB::table('kb_article_variants')->where('id', $article['variant_id'])->update(['summary' => 'Money is with you in one day.']);
        }
        test()->actingAs($admin, 'staff')->postJson('https://localhost/admin/kb/variants/'.$article['variant_id'].'/publish')->assertOk();
        bindTenant($tenant);
    }
    kbArticle($s, 'Only a draft');

    return $s;
}

it('FR-27: a pressed label goes to its target, in the label\'s own language or an old keyboard\'s words, and opens no ticket', function (): void {
    $scene = menuOfTargets(BotScene::open('direct'));

    $scene->says('Our rules');
    $rules = $scene->sent()[0];
    expect($rules['text'])->toBe(__('telegram.bot.link', ['url' => 'https://rules.fixture.example/en'], 'en'))
        ->and($rules['reply_markup']['inline_keyboard'])->toBe([[['text' => __('telegram.bot.link_open', [], 'en'), 'url' => 'https://rules.fixture.example/en']]]);

    // The phone still shows the keyboard of yesterday; a press on it is no question to the team.
    $scene->menu([['row' => 1, 'buttons' => [['label' => 'Terms', 'label_am' => 'ደንቦች', 'target_key' => 'rules']]]]);
    foreach (['our  RULES', 'Terms', 'ደንቦች'] as $label) {
        $scene->says($label);
    }
    expect(array_unique($scene->sentTexts()))->toHaveCount(1)->and($scene->sent())->toHaveCount(4)
        ->and(Ticket::query()->count())->toBe(0)
        ->and($scene->mark('Terms'))->toMatchArray(['act' => 'target', 'key' => 'rules', 'done' => true]);

    // Words that only contain a label are words.
    $scene->says('Terms are not clear to me');
    expect(Ticket::query()->count())->toBe(1);
});

it('FR-27: "talk to a person" makes one ticket; "ask the assistant" answers and leaves the next words to the assistant', function (): void {
    $scene = menuOfTargets(BotScene::open('hybrid'));
    $scene->says('Ask the assistant');
    expect($scene->sentTexts())->toBe([__('telegram.bot.free_chat', [], 'en')])->and(Ticket::query()->count())->toBe(0);

    $scene->says('Talk to us');
    expect(Ticket::query()->count())->toBe(1)->and(Ticket::query()->sole()->source)->toBe('ai_handoff');
});

it('BR-06/SEC-05: a target that is not there, or a link that is not https, is answered with words and logged, never executed', function (): void {
    Log::spy();
    $scene = menuOfTargets(BotScene::open('direct'));
    $scene->says('Unbound');
    // Past the screen's own check: whatever stands in the table, only https leaves.
    foreach (['http://rules.fixture.example', 'javascript:alert(1)', 'tg://resolve?domain=x'] as $url) {
        DB::table('telegram_flow_targets')->where('key', 'rules')->update(['target_ref' => $url]);
        $scene->says('Our rules');
    }

    expect($scene->sentTexts())->toBe(array_fill(0, 4, __('telegram.bot.unavailable', [], 'en')))
        ->and(array_filter($scene->sent(), static fn (array $send): bool => isset($send['reply_markup'])))->toBe([]);
    Log::shouldHaveReceived('warning')->with('telegram menu target cannot be shown', Mockery::on(static fn (array $context): bool => $context['reason'] === 'url_not_https'))->times(3);
    Log::shouldHaveReceived('warning')->with('telegram menu target cannot be shown', Mockery::on(static fn (array $context): bool => $context['reason'] === 'no_target'))->once();
});

it('Doc 10 FR-19/BR-04: a category is a list of its published articles; a press gives title and summary; a retired one says so', function (): void {
    $scene = menuOfTargets(BotScene::open('direct'));
    $kb = articlesOf($scene);
    $scene->target('articles', 'kb_category', $kb['category_id']);

    $scene->says('Articles');
    $list = $scene->sent()[0];
    expect($list['text'])->toBe(__('kb.flow.category_title', ['name' => 'Payments'], 'en'))
        ->and(array_column(array_merge(...$list['reply_markup']['inline_keyboard']), 'text'))->toEqualCanonicalizing(['Deposits', 'Withdrawals']);

    $scene->presses('Withdrawals');
    $article = $scene->sent()[1];
    expect($article['text'])->toBe("Withdrawals\n\nMoney is with you in one day.")
        ->and($scene->calls('answerCallbackQuery'))->toHaveCount(1)
        ->and(DB::table('outbox')->where('name', 'kb.article.viewed')->whereRaw("payload->>'variant_id' = ? AND payload->>'surface' = 'telegram'", [$kb['articles'][1]['variant_id']])->count())->toBe(1);

    // Retired after the list was shown: the tombstone, never silence.
    $scene->says('Articles');
    $this->actingAs($kb['admin'], 'staff')->postJson('https://localhost/admin/kb/variants/'.$kb['articles'][0]['variant_id'].'/unpublish')->assertOk();
    bindTenant($kb['tenant']);
    $scene->presses('Deposits');
    expect($scene->sentTexts()[3])->toBe(__('kb.tombstone.retired', [], 'en'))->and(Ticket::query()->count())->toBe(0);
});

it('FR-14/SEC-06: a button works once and for 15 minutes; a second press, an old one and a forged one get the neutral toast', function (): void {
    $scene = menuOfTargets(BotScene::open('direct'));
    $kb = articlesOf($scene);
    $scene->target('articles', 'kb_category', $kb['category_id']);
    $scene->says('Articles');
    $data = $scene->sent()[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
    expect(strlen($data))->toBeLessThanOrEqual(64);
    $listId = $scene->sent()[0]['_id'];

    $update = $scene->pressesData($data, $listId);
    $scene->deliver($update);               // Telegram sends the same update again: nothing at all
    $scene->pressesData($data, $listId);    // the customer presses again
    $nonces = app(CallbackNonce::class);
    $scene->pressesData($nonces->make($scene->bot->id, '~1', time() - 16 * 60), $listId);
    $scene->pressesData('~1:'.time().':0123456789abcdef', $listId);
    $scene->pressesData($nonces->make($scene->bot->id, 'nobody', time()), $listId);

    $toast = __('telegram.callback.neutral_toast', [], 'en');
    expect(array_map(static fn (array $ack): ?string => $ack['text'] ?? null, $scene->calls('answerCallbackQuery')))->toBe([null, $toast, $toast, $toast, $toast])
        ->and($scene->sent())->toHaveCount(2, 'the list and one article');
});

it('SEC-05: a signed key opens only what this bot registered under it; a choice only what its own message offered', function (): void {
    $scene = menuOfTargets(BotScene::open('direct'));
    $nonces = app(CallbackNonce::class);
    $scene->says('Our rules');
    $sent = $scene->sent()[0]['_id'];

    $scene->pressesData($nonces->make($scene->bot->id, 'rules', time()), $sent);
    expect($scene->sent())->toHaveCount(2)->and($scene->sentTexts()[1])->toBe($scene->sentTexts()[0]);

    $scene->pressesData($nonces->make($scene->bot->id, '~1', time()), $sent);   // that message offered no choice
    $scene->pressesData($nonces->make($scene->bot->id, '~1', time()), 555);     // no such message
    expect($scene->sent())->toHaveCount(2);

    // Another bot of the same company has the key, this one does not.
    DB::table('telegram_flow_targets')->where('key', 'rules')->delete();
    $scene->pressesData($nonces->make($scene->bot->id, 'rules', time() - 1), $sent);
    expect($scene->sent())->toHaveCount(2);
});

it('SEC-06: two customers with the same menu in the same second may each press once', function (): void {
    $scene = menuOfTargets(BotScene::open('direct'));
    $data = app(CallbackNonce::class)->make($scene->bot->id, 'chat', time());
    foreach ([BotScene::CHAT, 900000889] as $chat) {
        $scene->says('/menu', chat: $chat);
        $scene->pressesData($data, 7, $chat);
    }
    expect(array_filter($scene->sentTexts(), static fn (string $text): bool => $text === __('telegram.bot.free_chat', [], 'en')))->toHaveCount(2);
});

it('FR-14: the ACK is the first thing Telegram hears of a press, before the lane sends the answer', function (): void {
    $scene = menuOfTargets(BotScene::open('direct'));
    $scene->says('/language');
    $before = count($scene->asked());
    $scene->pressesData(app(CallbackNonce::class)->make($scene->bot->id, 'chat', time()), 7);
    expect(array_slice($scene->asked(), $before))->toBe(['answerCallbackQuery', 'sendMessage']);
});

it('FR-27 on a business account: the menu comes only when asked, as numbered text without buttons, and a number is understood', function (): void {
    $scene = menuOfTargets(BotScene::open('business'));
    $kb = articlesOf($scene);
    $scene->target('articles', 'kb_category', $kb['category_id']);

    $scene->says('/menu', business: true);
    $menu = $scene->sent()[0];
    expect($menu['text'])->toBe(__('telegram.bot.menu', [], 'en')."\n\n1. Articles\n2. Ask the assistant\n3. Our rules\n4. Talk to us\n5. Unbound\n\n".__('workflow.flow.choose_number', [], 'en'))
        ->and($menu)->not->toHaveKey('reply_markup')
        ->and($menu['business_connection_id'])->toBe(BotScene::ACCOUNT)
        ->and(Ticket::query()->count())->toBe(0);

    $scene->says('1', business: true);
    expect($scene->sentTexts()[1])->toContain('1. ')->toContain('2. ')->toContain('Deposits');
    $scene->says('፩', business: true);      // an Amharic phone's own digit
    expect($scene->sentTexts()[2])->toStartWith("Deposits\n\n".__('telegram.bot.article_no_summary', [], 'en'))->not->toContain('telebirr settle')->toContain('1. '.__('telegram.bot.talk_to_person', [], 'en'));
    $scene->says('1.', business: true);
    expect(Ticket::query()->count())->toBe(1);
    expect(DB::table('messages')->whereRaw("channel_meta->'buttons' IS NOT NULL")->count())->toBe(0);
});

it('FR-27 on a business account: a label without a menu before it, a number after an agent wrote, and a number that is not offered are ordinary messages', function (): void {
    $scene = menuOfTargets(BotScene::open('business'));
    $scene->says('Our rules', business: true);          // nobody showed a menu
    expect($scene->mark('Our rules'))->toBeNull()->and(Ticket::query()->count())->toBe(1);

    $scene->says('/menu', business: true);
    $scene->says('9', business: true);
    expect($scene->mark('9'))->toBeNull();

    app(App\Domain\Conversations\Outbound\ComposeOutbound::class)->compose($scene->conversation(), 'agent', App\Models\User::factory()->create()->identifier(), 'text', 'How many accounts do you have, 1 or 2?', 'fixture-agent');
    $scene->settle();
    $sent = count($scene->sent());
    $scene->says('2', business: true);
    expect($scene->mark('2'))->toBeNull('the customer answers the agent')->and($scene->sent())->toHaveCount($sent);
});

it('Business chats get no menu nobody asked for: a published menu and all texts change nothing about an ordinary message', function (): void {
    $scene = menuOfTargets(BotScene::open('business'))->templates(['greeting' => 'Hello', 'window_guidance' => 'Later', 'redirect' => 'Go there']);
    $scene->says('Good morning', business: true);
    expect($scene->sent())->toHaveCount(1)->and($scene->sent()[0]['text'])->toContain('A member of our team will be with you shortly');
    $scene->says('Are you there?', business: true);
    expect($scene->sent())->toHaveCount(1);
});

it('FR-17: a question and a menu press in one breath — the question still gets its ticket', function (): void {
    $scene = menuOfTargets(BotScene::open('direct'));
    $scene->saysAtOnce('My money is gone', '/menu');
    expect(Ticket::query()->count())->toBe(1)
        ->and($scene->sentTexts())->toContain(__('telegram.bot.menu', [], 'en'));
});

it('C-07: when the cache does not answer, a pressed label still opens its target: the menu is read from the database', function (): void {
    $scene = menuOfTargets(BotScene::open('direct'));
    $broken = Mockery::mock(Illuminate\Contracts\Redis\Factory::class);
    $broken->shouldReceive('connection')->andThrow(new RedisException('Connection lost'));
    app()->bind(App\Domain\Telegram\Direct\MenuDesigner::class, static fn () => new App\Domain\Telegram\Direct\MenuDesigner($broken, app(App\Support\Tenancy\TenantContext::class)));

    $scene->says('Our rules');
    expect(Message::query()->where('direction', 'in')->count())->toBe(1)->and($scene->mark('Our rules')['done'])->toBeTrue()
        ->and($scene->sent())->toHaveCount(1)->and(Ticket::query()->count())->toBe(0);
});
