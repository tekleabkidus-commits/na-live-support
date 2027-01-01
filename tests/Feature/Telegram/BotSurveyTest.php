<?php

declare(strict_types=1);

use App\Domain\Customers\Rg\RgFlagService;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Tests\Support\Telegram\BotScene;

/*
|--------------------------------------------------------------------------
| Doc 12 FR-24/FR-25, T-08, EC-11, Doc 05 FR-28 `resolved_csat` — the survey on Telegram (ADR 0082)
|--------------------------------------------------------------------------
*/

beforeEach(function (): void {
    $this->committed = null;
});

afterEach(function (): void {
    if ($this->committed !== null) {
        cleanupTenants([$this->committed]);
    }
});

/** A ticket by /human or an ordinary business message, solved by a person. */
function solvedOn(BotScene $scene, bool $business): Ticket
{
    $scene->says('I need help', business: $business);
    $ticket = Ticket::query()->sole();
    $scene->resolve($ticket);

    return $ticket;
}

function answerOfSurvey(): ?object
{
    return DB::table('survey_responses')->first(['score', 'comment', 'edited_at']);
}

it('in the bot\'s own chat: the operator\'s text with five buttons; one press is one score, and the customer hears thanks', function (): void {
    $scene = BotScene::open('direct')->templates(['resolved_csat' => 'Your request is solved, {{first_name}}. How did we do?']);
    $ticket = solvedOn($scene, false);

    $ask = $scene->sent()[1];
    $row = $ask['reply_markup']['inline_keyboard'];
    expect($ask['text'])->toBe("Your request is solved, Fixture. How did we do?\n\n".__('telegram.bot.survey_scale', [], 'en'))
        ->and($row)->toHaveCount(1)->and(array_column($row[0], 'text'))->toBe(['1', '2', '3', '4', '5'])
        ->and(max(array_map(static fn (array $button): int => strlen($button['callback_data']), $row[0])))->toBeLessThanOrEqual(64);

    $press = $scene->presses('4');
    $scene->deliver($press);
    $scene->presses('4');
    expect(answerOfSurvey()->score)->toBe(4)
        ->and(DB::table('outbox')->where('name', 'csat.received')->count())->toBe(1)
        ->and($scene->sent())->toHaveCount(3, 'one thank-you')
        ->and($scene->calls('answerCallbackQuery')[0]['text'])->toBe(__('telegram.bot.survey_saved', [], 'en'));

    // Another score within the hour replaces it, and nobody is thanked twice.
    $scene->presses('2');
    expect(answerOfSurvey()->score)->toBe(2)->and(DB::table('survey_responses')->count())->toBe(1)
        ->and($ticket->refresh()->status)->toBe('resolved');
});

it('on a business account: a number to type, no buttons; the number is the score and opens nothing again', function (): void {
    $scene = BotScene::open('business')->templates(['resolved_csat' => 'Solved. How did we do?']);
    $ticket = solvedOn($scene, true);
    $ask = $scene->sent()[1];
    expect($ask['text'])->toBe("Solved. How did we do?\n\n".__('telegram.bot.survey_number', [], 'en'))->and($ask)->not->toHaveKey('reply_markup');

    $scene->says('5', business: true);
    expect(answerOfSurvey()->score)->toBe(5)->and($ticket->refresh()->status)->toBe('resolved')->and(Ticket::query()->count())->toBe(1);

    // A better thought within the hour.
    $scene->says('4', business: true);
    expect(answerOfSurvey()->score)->toBe(4)->and(DB::table('survey_responses')->count())->toBe(1);

    // Words after a survey are the next problem, and reach a person.
    $scene->says('It is broken again', business: true);
    expect($ticket->refresh()->status)->toBe('open');
});

it('on a business account: a text that Telegram gets in two messages is still one question, and the number answers it', function (): void {
    $scene = BotScene::open('business')->templates(['resolved_csat' => 'Solved.'.str_repeat(' How did we do?', 270)]);
    $ticket = solvedOn($scene, true);
    expect($scene->sent())->toHaveCount(3);

    $scene->says('5', business: true);
    expect(answerOfSurvey()?->score)->toBe(5)->and($ticket->refresh()->status)->toBe('resolved');
});

it('a comment is a REPLY to the thank-you; it lands on the survey and opens no ticket', function (): void {
    $scene = BotScene::open('direct')->templates(['resolved_csat' => 'Solved.']);
    $ticket = solvedOn($scene, false);
    $scene->presses('1');
    $thanks = $scene->sent()[2];
    expect($thanks['text'])->toBe(__('telegram.bot.survey_comment', [], 'en'));

    $scene->says('It took three days', more: ['reply_to_message' => ['message_id' => $thanks['_id'], 'date' => 1, 'chat' => ['id' => BotScene::CHAT, 'type' => 'private']]]);
    expect(answerOfSurvey()->score)->toBe(1)->and(answerOfSurvey()->comment)->toBe('It took three days')
        ->and($ticket->refresh()->status)->toBe('resolved');
});

it('NOTHING NEW: without the operator\'s text there is no survey, no row, no cooldown, and "5" is an ordinary message', function (bool $business): void {
    $scene = BotScene::open('hybrid')->templates(['handoff' => 'A person is coming.']);
    $ticket = solvedOn($scene, $business);
    expect($scene->sent())->toHaveCount(1)->and(DB::table('surveys')->count())->toBe(0);
    $scene->says('5', business: $business);
    expect($ticket->refresh()->status)->toBe('open');
})->with([true, false]);

it('nobody is asked who cannot answer or must not be asked, and no cooldown starts', function (Closure $before): void {
    $scene = BotScene::open('business')->templates(['resolved_csat' => 'Solved.']);
    $scene->says('I need help', business: true);
    $before($scene->conversation());
    $scene->resolve(Ticket::query()->sole());
    expect(DB::table('surveys')->count())->toBe(0)->and(array_filter($scene->sentTexts(), static fn (string $text): bool => str_starts_with($text, 'Solved.')))->toBe([]);
})->with([
    'the 24 hours are over' => [fn ($c) => DB::table('conversations')->where('id', $c->identifier())->update(['reply_window_expires_at' => DB::raw("clock_timestamp() - interval '1 minute'")])],
    'the account is paused' => [fn ($c) => DB::table('telegram_business_connections')->update(['state' => 'paused'])],
    'the account may not reply' => [fn ($c) => DB::table('telegram_business_connections')->update(['can_reply' => false])],
    'the customer is blocked' => [fn ($c) => DB::table('customers')->where('id', $c->customer_id)->update(['blocked' => true])],
    'gambling harm (Doc 08 FR-15)' => [fn ($c) => app(RgFlagService::class)->set($c->customer_id, 'fixture: self-exclusion', 'staff', grantAllPermissions(ticketActor([]))->identifier())],
]);

it('N-14: spam gets no survey, also when it was solved first and marked before the survey went out', function (array $states): void {
    $scene = BotScene::open('direct')->templates(['resolved_csat' => 'Solved.']);
    $scene->says('Buy now');
    $agent = grantPermissions(App\Models\User::factory()->create(), ['tickets.status.change', 'tickets.spam.mark', 'tickets.reopen'], 'Fixture Spam');
    foreach ($states as $state) {
        app(TicketTransitionService::class)->transition(Ticket::query()->sole(), TicketStatus::from($state), TransitionContext::staff($agent, 'fixture: an advertisement'));
    }
    $scene->settle();
    expect(DB::table('surveys')->count())->toBe(0);
})->with([[['spam']], [['open', 'resolved', 'open', 'spam']]]);

it('FR-24: a second solved ticket within the cooldown asks nothing', function (): void {
    $scene = BotScene::open('direct')->templates(['resolved_csat' => 'Solved.']);
    $ticket = solvedOn($scene, false);
    $scene->says('Again');
    $scene->resolve($ticket->refresh());
    expect(DB::table('surveys')->count())->toBe(1);
});

/** The app may not move these times (grants), so the drill does it as the owner of the tables. */
function backdate(string $tenantId, string $sql): void
{
    commitFixtures();
    test()->committed = $tenantId;
    DB::connection('pgsql_migrator')->statement("SELECT set_config('app.tenant_id', ?, false)", [$tenantId]);
    DB::connection('pgsql_migrator')->statement($sql);
}

it('EC-11: after 72 hours a press is answered politely and changes nothing', function (): void {
    $scene = BotScene::open('direct')->templates(['resolved_csat' => 'Solved.']);
    $ticket = solvedOn($scene, false);
    backdate($scene->bot->tenant_id, "UPDATE surveys SET expires_at = clock_timestamp() - interval '1 minute'");
    $scene->presses('5');
    expect(DB::table('survey_responses')->count())->toBe(0)
        ->and($scene->calls('answerCallbackQuery')[0]['text'])->toBe(__('workflow.csat.window_closed', [], 'en'))
        ->and($ticket->refresh()->status)->toBe('resolved');
});

it('FR-25: an hour after the answer the score stays as it is', function (): void {
    $scene = BotScene::open('direct')->templates(['resolved_csat' => 'Solved.']);
    solvedOn($scene, false);
    $scene->presses('3');
    backdate($scene->bot->tenant_id, "UPDATE survey_responses SET responded_at = clock_timestamp() - interval '61 minutes'");
    $scene->presses('5');
    expect(answerOfSurvey()->score)->toBe(3);
});

it('SEC-05: a score button works only in the chat that was asked', function (): void {
    $scene = BotScene::open('direct')->templates(['resolved_csat' => 'Solved.']);
    solvedOn($scene, false);
    $data = $scene->sent()[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
    $scene->says('/menu', chat: 900000889);
    $scene->pressesData($data, 7, 900000889);
    $scene->pressesData('csat:'.str_repeat('a', 48).':5', 7);
    $scene->pressesData(substr($data, 0, -1).'9', 7);
    expect(DB::table('survey_responses')->count())->toBe(0)
        ->and(array_unique(array_column($scene->calls('answerCallbackQuery'), 'text')))->toBe([__('telegram.callback.neutral_toast', [], 'en')]);
});

it('the inbox shows the survey text, and none of what lies between the bot and the customer', function (): void {
    $scene = BotScene::open('direct')->templates(['resolved_csat' => 'Solved.']);
    $scene->menu([['row' => 1, 'buttons' => [['label' => 'Rules', 'target_key' => 'rules']]]]);
    solvedOn($scene, false);
    $scene->says('/menu');
    $agent = grantAllPermissions(ticketActor([]));
    $thread = $this->actingAs($agent, 'staff')->getJson('https://localhost/inbox/thread/'.$scene->conversation()->identifier())->assertOk();
    expect($thread->getContent())->toContain('Solved.')->not->toContain('token')->not->toContain('csat')->not->toContain('keyboard')->not->toContain('"bot"');
});
