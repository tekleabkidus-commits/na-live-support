<?php

declare(strict_types=1);

use App\Domain\Ai\Config\ConfigVersions;
use App\Domain\Ai\Guards\FixturesOnlyEgress;
use App\Domain\Ai\Providers\FakeDriver;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Domain\Ai\Providers\ProviderResponse;
use App\Domain\Forms\FormPublisher;
use App\Domain\Forms\FormWriter;
use App\Domain\Hours\CalendarWriter;
use App\Models\Message;
use App\Models\Ticket;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Telegram\BotScene;

/*
|--------------------------------------------------------------------------
| Doc 05 FR-28, §14 — the operator's texts at their moment, and the rules that hold around the bot
|--------------------------------------------------------------------------
*/

/** The company is closed at every hour of the week. */
function alwaysClosed(): void
{
    $now = DB::selectOne("SELECT extract(isodow FROM clock_timestamp() + interval '3 days')::int AS day")->day;
    app(CalendarWriter::class)->create('Fixture closed', 'Africa/Addis_Ababa', [$now => [['open' => '03:00', 'close' => '03:01']]], (string) Str::uuid7(), isTenantDefault: true);
}

function chatbotOn(): void
{
    $actor = (string) Str::uuid7();
    $configs = app(ConfigVersions::class);
    $configs->publish($configs->draft('thresholds', 'default', ['chatbot_enabled' => true, 'rg_min' => 0.8, 'handoff_below' => 0.3, 'auto_resolve_min' => 0.85, 'spam_min' => 0.9], $actor), $actor);
}

it('FR-28 off_hours: while the team is closed the customer hears that one text instead of the handoff text, never both', function (bool $business): void {
    $scene = BotScene::open('hybrid')->templates(['handoff' => 'A person is coming.', 'off_hours' => 'We are closed now, {{first_name}}. We answer in the morning.']);
    alwaysClosed();
    $scene->says('My money is gone', business: $business);
    expect($scene->sent())->toHaveCount(1)
        ->and($scene->sent()[0]['text'])->toContain('We are closed now, Fixture. We answer in the morning.')->not->toContain('A person is coming.')
        ->and(Ticket::query()->count())->toBe(1);
})->with([true, false]);

it('FR-28 off_hours: closed without that text, the handoff text is used; open, the off-hours text is not', function (): void {
    $scene = BotScene::open('direct')->templates(['handoff' => 'A person is coming.']);
    alwaysClosed();
    $scene->says('/human');
    expect($scene->sentTexts()[0])->toEndWith('A person is coming.');

    $scene = BotScene::open('direct')->templates(['handoff' => 'A person is coming.', 'off_hours' => 'Closed.']);
    $scene->says('/human');
    expect($scene->sentTexts()[0])->toEndWith('A person is coming.');
});

it('C-08: customer language, then the company\'s, then English; a text with a variable nobody knows is not sent', function (): void {
    $scene = BotScene::open('direct')->templates(['greeting' => 'English hello'])->templates(['greeting' => 'ሰላም {{nobody_knows}}'], 'am');
    $scene->says('ሰላም');                    // writes Amharic
    $scene->says('/start');
    expect(collect($scene->sentTexts())->last())->toBe('English hello');

    DB::table('telegram_templates')->where('language', 'am')->update(['body' => 'ሰላም {{ first_name }}']);
    $scene->says('/start');
    expect(collect($scene->sentTexts())->last())->toBe('ሰላም Fixture');
    foreach ($scene->sentTexts() as $text) {
        expect($text)->not->toContain('{{')->not->toMatch('/telegram\.bot|workflow\.|kb\./');
    }
});

it('a customer without a name is greeted without a hole in the sentence', function (): void {
    $scene = BotScene::open('direct')->templates(['greeting' => 'Hello {{first_name}}, how can we help?']);
    $scene->says('/start', more: ['from' => ['id' => BotScene::CHAT, 'is_bot' => false, 'first_name' => '', 'username' => 'fixture_player']]);
    expect($scene->sentTexts())->toBe(['Hello, how can we help?']);
});

it('Doc 09 FR-19a: /start with the assistant on and no text of the operator says that it is an AI', function (): void {
    $scene = BotScene::open('direct');
    chatbotOn();
    $scene->says('/start');
    expect($scene->sentTexts())->toHaveCount(1)->and($scene->sentTexts()[0])->toContain('AI')
        ->and(Message::query()->where('direction', 'out')->sole()->author_type)->toBe('ai');
});

it('FR-28: with the assistant on, the greeting that the company published goes out, and not the assistant\'s', function (): void {
    $scene = BotScene::open('direct')->templates(['greeting' => 'Welcome, {{first_name}}.']);
    chatbotOn();
    $scene->says('/start');
    expect($scene->sentTexts())->toBe(['Welcome, Fixture.']);
});

it('Doc 09 FR-13: gambling harm in the answer to a form question is heard, and the form does not get in its way', function (): void {
    $scene = BotScene::open('direct');
    $author = grantAllPermissions(ticketActor([]))->identifier();
    $formId = app(FormWriter::class)->create(['name' => 'Fixture form'], $author);
    app(FormPublisher::class)->publish($formId, ['languages' => ['en', 'am'], 'steps' => [['key' => 'one', 'title' => ['en' => 'A', 'am' => 'ሀ'], 'fields' => [
        ['key' => 'what', 'type' => 'text', 'required' => true, 'label' => ['en' => 'What happened?', 'am' => 'ምን?']],
        ['key' => 'when', 'type' => 'text', 'required' => true, 'label' => ['en' => 'When?', 'am' => 'መቼ?']],
    ]]]], $author);
    $scene->menu([['row' => 1, 'buttons' => [['label' => 'Problem', 'target_key' => 'form']]]]);
    $scene->target('form', 'form', $formId);
    $scene->says('Problem');

    $driver = new FakeDriver(new FixturesOnlyEgress);
    $driver->queue(new ProviderResponse((string) json_encode(['intent' => 'rg_risk', 'sentiment' => -2, 'urgency' => 3, 'spam' => 0, 'rg_risk' => 0.95]), 400, 50));
    $driver->queue(new ProviderResponse((string) json_encode(['rg_risk' => 0.95, 'evidence' => 'chasing losses']), 100, 20));
    app(ProviderRegistry::class)->swap('fake-bot', $driver);
    config(['ai.default_routing.fast' => [['provider' => 'fake-bot', 'model' => 'm']], 'ai.default_routing.strong' => [['provider' => 'fake-bot', 'model' => 'm']]]);
    $scene->says('[FIXTURE] I cannot stop betting, I lost my rent money');

    expect(DB::table('customers')->where('id', $scene->conversation()->customer_id)->value('rg_flag'))->toBeTrue()
        ->and(DB::table('ai_decisions')->where('action', 'rg_override')->count())->toBe(1);
});

it('Doc 09 FR-13: gambling harm is heard in a message that gets the redirect; any other message there gets the redirect alone', function (): void {
    $scene = BotScene::open('business')->templates(['redirect' => 'Please write to @BrandSupport.']);
    $driver = new FakeDriver(new FixturesOnlyEgress);
    foreach ([['intent' => 'deposits', 'rg_risk' => 0.0], ['intent' => 'rg_risk', 'rg_risk' => 0.95], ['rg_risk' => 0.95, 'evidence' => 'chasing losses']] as $answer) {
        $driver->queue(new ProviderResponse((string) json_encode($answer + ['sentiment' => -1, 'urgency' => 1, 'spam' => 0]), 400, 50));
    }
    app(ProviderRegistry::class)->swap('fake-bot', $driver);
    config(['ai.default_routing.fast' => [['provider' => 'fake-bot', 'model' => 'm']], 'ai.default_routing.strong' => [['provider' => 'fake-bot', 'model' => 'm']]]);

    $scene->says('[FIXTURE] where is my deposit');
    expect(Ticket::query()->count())->toBe(0)->and($scene->sentTexts())->toBe(['Please write to @BrandSupport.']);

    $scene->says('[FIXTURE] I cannot stop betting, I lost my rent money');
    expect(DB::table('customers')->where('id', $scene->conversation()->customer_id)->value('rg_flag'))->toBeTrue()
        ->and(DB::table('ai_decisions')->where('action', 'rg_override')->count())->toBe(1)
        ->and(Ticket::query()->count())->toBe(1);
});

it('Doc 09 FR-07: the answer to a form question is read, and answered by nobody else', function (): void {
    $scene = BotScene::open('direct')->templates(['handoff' => 'A person is coming.']);
    $author = grantAllPermissions(ticketActor([]))->identifier();
    $formId = app(FormWriter::class)->create(['name' => 'Fixture form'], $author);
    app(FormPublisher::class)->publish($formId, ['languages' => ['en', 'am'], 'steps' => [['key' => 'one', 'title' => ['en' => 'A', 'am' => 'ሀ'], 'fields' => [
        ['key' => 'what', 'type' => 'text', 'required' => true, 'label' => ['en' => 'What happened?', 'am' => 'ምን?']],
        ['key' => 'when', 'type' => 'text', 'required' => true, 'label' => ['en' => 'When?', 'am' => 'መቼ?']],
    ]]]], $author);
    $scene->menu([['row' => 1, 'buttons' => [['label' => 'Problem', 'target_key' => 'form']]]]);
    $scene->target('form', 'form', $formId);
    $scene->says('Problem');
    $scene->says('My deposit did not arrive');
    expect($scene->sentTexts())->toBe(['What happened?', 'When?'])->and(Ticket::query()->count())->toBe(0);
});

it('BR-02: a blocked customer gets no answer from the bot', function (): void {
    $scene = BotScene::open('direct')->templates(['greeting' => 'Hello']);
    $scene->says('/start');
    DB::table('customers')->update(['blocked' => true]);
    $scene->says('/start');
    $scene->says('/human');
    expect($scene->sentTexts())->toBe(['Hello'])->and(Ticket::query()->count())->toBe(0);
});

it('C-09: the job of a command was lost — the sweep has it answered once, and still makes no ticket', function (): void {
    $scene = BotScene::open('direct')->templates(['greeting' => 'Hello']);
    $scene->loses('/start');
    commitFixtures();
    DB::connection('pgsql_platform')->update("UPDATE messages SET created_at = created_at - interval '5 minutes' WHERE conversation_id = ?", [$scene->conversation()->identifier()]);
    $answers = static fn (): array => DB::table('messages')->where('direction', 'out')->pluck('body')->all();

    try {
        expect($answers())->toBe([]);
        foreach ([1, 2] as $run) {
            expect(asPlatformWorker(static fn (): int => Artisan::call('conversations:ticketless-sweep')))->toBe(0);
            bindTenant($scene->bot->tenant_id);
            expect($answers())->toBe(['Hello'], 'run '.$run)->and(Ticket::query()->count())->toBe(0);
        }
    } finally {
        cleanupTenants([$scene->bot->tenant_id]);
    }
});

it('FR-23/FR-28 window_guidance: the agent reads the operator\'s words in the closed composer; the customer gets no message', function (): void {
    $scene = BotScene::open('business')->templates(['window_guidance' => 'Call the customer, or wait until the customer writes.']);
    $scene->says('Hello', business: true);
    $sent = count($scene->sent());
    $agent = grantAllPermissions(ticketActor([]));
    $url = 'https://localhost/inbox/thread/'.$scene->conversation()->identifier();
    expect($this->actingAs($agent, 'staff')->getJson($url)->assertOk()->json('conversation.window_guidance'))->toBe('Call the customer, or wait until the customer writes.')
        ->and($scene->sent())->toHaveCount($sent);

    bindTenant($scene->bot->tenant_id);
    DB::table('telegram_templates')->delete();
    expect($this->actingAs($agent, 'staff')->getJson($url)->assertOk()->json('conversation.window_guidance'))->toBeNull();
});
