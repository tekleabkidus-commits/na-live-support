<?php

declare(strict_types=1);

use App\Domain\Telegram\Direct\TemplateResolver;
use App\Models\Message;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Tests\Support\Telegram\BotScene;

/*
|--------------------------------------------------------------------------
| Doc 05 FR-25/FR-27/FR-28 — the five commands, the menu and the templates, as the customer meets them
|--------------------------------------------------------------------------
| Through the real webhook, the real consumers and the real lane (BotScene). The AI is off: no provider
| answers and no chatbot is published, which is the state of the live system.
*/

const BOT_MENU = [
    ['row' => 1, 'buttons' => [['label' => 'Deposits', 'label_am' => 'ገቢ', 'target_key' => 'deposits'], ['label' => 'Talk to us', 'label_am' => 'ያናግሩን', 'target_key' => 'person']]],
    ['row' => 2, 'buttons' => [['label' => 'Our rules', 'target_key' => 'rules']]],
];

/** @return array<string, string> all six texts, so that the language is complete (§14) */
function sixTexts(string $prefix): array
{
    return array_combine(TemplateResolver::REQUIRED_KEYS, array_map(static fn (string $key): string => $prefix.' '.$key.' @BrandSupport', TemplateResolver::REQUIRED_KEYS));
}

it('FR-25 /start: greets with the operator\'s text and the menu; opens no ticket and starts nothing', function (): void {
    $scene = BotScene::open('direct')->templates(['greeting' => 'Hello {{first_name}}! How can we help?']);
    $scene->menu(BOT_MENU);

    $scene->says('/start src-app_ctx-deposit');

    $sent = $scene->sent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['text'])->toBe('Hello Fixture! How can we help?')
        ->and($sent[0]['reply_markup']['keyboard'])->toBe([[['text' => 'Deposits'], ['text' => 'Talk to us']], [['text' => 'Our rules']]])
        ->and(Ticket::query()->count())->toBe(0)
        ->and(DB::table('ai_decisions')->count())->toBe(0)
        ->and(DB::table('telegram_acquisitions')->value('source'))->toBe('app');
    // The command stays in the thread, and the answer stands next to it with no person as its author.
    expect(Message::query()->where('direction', 'in')->sole()->body)->toBe('/start src-app_ctx-deposit')
        ->and(Message::query()->where('direction', 'out')->sole()->author_type)->toBe('system');
});

it('FR-25 /start with nothing set up: who presses START is greeted with the shipped words, and it is still no ticket', function (): void {
    $scene = BotScene::open('hybrid');
    $scene->says('/start');

    expect($scene->sentTexts())->toBe(['Hello Fixture. How can we help you today?'])
        ->and(Ticket::query()->count())->toBe(0)->and($scene->mark('/start')['done'])->toBeTrue();
});

it('C-09: the same update twice, and the same event twice, give one answer', function (): void {
    $scene = BotScene::open('direct')->templates(['greeting' => 'Hello']);
    $update = $scene->says('/start');
    $scene->deliver($update);
    $scene->redeliver('message.received');

    expect($scene->sentTexts())->toBe(['Hello']);
});

it('FR-25 /menu: the published keyboard in the customer\'s language; without one a plain line', function (): void {
    $scene = BotScene::open('direct');
    $scene->says('/menu');
    expect($scene->sentTexts())->toBe([__('telegram.bot.no_menu', [], 'en')]);

    $scene->menu(BOT_MENU);
    $scene->says('ሰላም', chat: 900000889);     // a customer who writes Amharic
    $scene->says('/menu', chat: 900000889);
    $last = collect($scene->sent())->last();
    expect($last['text'])->toBe(__('telegram.bot.menu', [], 'am'))
        ->and($last['reply_markup']['keyboard'][0])->toBe([['text' => 'ገቢ'], ['text' => 'ያናግሩን']])
        ->and($last['reply_markup']['keyboard'][1])->toBe([['text' => 'Our rules']], 'a label without a translation stays what it is');
});

it('FR-25 /status: the customer\'s own requests in plain words, never another customer\'s', function (): void {
    $scene = BotScene::open('direct');
    $scene->says('/status');
    $scene->says('/menu', chat: 900000889);
    $mine = $scene->conversation();
    $other = $scene->conversation(900000889);
    foreach ([[$mine, 31, 'pending_customer'], [$mine, 32, 'closed'], [$other, 99, 'open']] as [$conversation, $number, $state]) {
        DB::table('tickets')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $scene->bot->tenant_id, 'conversation_id' => $conversation->identifier(),
            'customer_id' => $conversation->customer_id, 'number' => $number, 'status' => $state, 'priority' => 'normal', 'source' => 'agent']);
    }
    $scene->says('/status');

    $texts = array_values(array_filter($scene->sentTexts(), static fn (string $text): bool => ! str_contains($text, 'menu')));
    expect($texts[0])->toBe(__('telegram.bot.status_none', [], 'en'))
        ->and($texts[1])->toBe("Your open requests:\nNumber 31: we are waiting for your answer\n\nSolved recently:\nNumber 32: solved")
        ->and($texts[1])->not->toContain('99');
});

it('FR-25 /human with the AI off: ONE ticket for a person, and the handoff template as the one answer', function (): void {
    $scene = BotScene::open('direct')->templates(['handoff' => '{{first_name}}, we are creating your ticket. Wait: {{queue_wait}}.']);
    $scene->says('/human');
    $scene->redeliver('message.received');
    $scene->redeliver('telegram.handoff_requested');

    $ticket = Ticket::query()->sole();
    expect($ticket->status)->toBe('new')->and($ticket->source)->toBe('ai_handoff')
        ->and(DB::table('events')->where('name', 'ai.handoff.created')->value('payload'))->toContain('customer_request');
    expect($scene->sent())->toHaveCount(1)
        ->and($scene->sent()[0]['text'])->toContain('Fixture, we are creating your ticket. Wait: ')
        ->and($scene->sent()[0]['text'])->not->toContain('{{')
        ->and($scene->sent()[0]['text'])->not->toContain('A member of our team will be with you shortly', 'the platform\'s text went out beside the operator\'s');

    // Asked again while the ticket is open: no second one (Doc 04 BR-05), and the customer hears its number.
    $scene->says('/human');
    expect(Ticket::query()->count())->toBe(1)
        ->and($scene->sentTexts()[1])->toBe(__('telegram.bot.with_person', ['number' => $ticket->number], 'en'));
});

it('FR-25 /human, Doc 06 BR-05: an ended ticket is opened again instead of a second one', function (): void {
    $scene = BotScene::open('direct')->templates(['handoff' => 'A person is coming.']);
    $scene->says('/human');
    $ticket = Ticket::query()->sole();
    $scene->resolve($ticket);

    $scene->says('/human');
    expect(Ticket::query()->count())->toBe(1)
        ->and($ticket->refresh()->status)->toBe('open')
        ->and($scene->sentTexts())->toHaveCount(2)
        ->and($scene->sentTexts()[1])->toBe('A person is coming.');
});

it('Doc 12 FR-09: a command starts no "answer the customer" clock; asking for a person again does', function (): void {
    $scene = BotScene::open('direct');
    app(App\Domain\Sla\Policies\PolicyWriter::class)->create([
        'name' => 'Fixture reply clocks', 'match_conditions' => [], 'clock_mode' => 'calendar',
        'targets' => ['normal' => ['first_response_s' => 600, 'next_response_s' => 900, 'resolution_s' => 86400]],
    ], (string) Str::uuid7());
    $scene->says('/human');
    $clocks = static fn (): int => DB::table('sla_instance_stages')->where('stage', 'next_response')->count();

    $scene->says('/status');
    $scene->says('/menu');
    expect($clocks())->toBe(0);
    $scene->says('/human');
    expect($clocks())->toBe(1);
});

it('Doc 12 FR-09: the menu button "talk to a person" starts the same clock as /human, pressed or typed as a number', function (bool $business): void {
    $scene = BotScene::open('hybrid');
    $scene->menu(BOT_MENU);
    $scene->target('person', 'human_handoff')->target('rules', 'url', 'https://fixture.example/rules');
    app(App\Domain\Sla\Policies\PolicyWriter::class)->create([
        'name' => 'Fixture reply clocks', 'match_conditions' => [], 'clock_mode' => 'calendar',
        'targets' => ['normal' => ['first_response_s' => 600, 'next_response_s' => 900, 'resolution_s' => 86400]],
    ], (string) Str::uuid7());
    $press = static function (int $n, string $label) use ($scene, $business): void {
        $business ? $scene->says('/menu', business: true) : null;
        $scene->says($business ? (string) $n : $label, business: $business);
    };
    $clocks = static fn (): int => DB::table('sla_instance_stages')->where('stage', 'next_response')->count();

    $press(2, 'Talk to us');
    expect(Ticket::query()->count())->toBe(1);
    $press(3, 'Our rules');
    expect($clocks())->toBe(0);
    $press(2, 'Talk to us');
    expect($clocks())->toBe(1)->and(Ticket::query()->count())->toBe(1);
})->with([false, true]);

it('a command after the ticket was solved does not open it again', function (): void {
    $scene = BotScene::open('direct');
    $scene->says('/human');
    $ticket = Ticket::query()->sole();

    $scene->resolve($ticket);
    $scene->says('/status');
    $scene->says('/menu');
    expect($ticket->refresh()->status)->toBe('resolved')->and(Ticket::query()->count())->toBe(1);

    // The control: words do open it.
    $scene->says('It is broken again');
    expect($ticket->refresh()->status)->toBe('open');
});

it('FR-25 /language, §14: offers the complete languages by their own names, keeps the choice on the profile, and speaks it', function (): void {
    $scene = BotScene::open('direct')->templates(sixTexts('EN'))->templates(sixTexts('AM'), 'am')->templates(['greeting' => 'Bonjour'], 'fr');
    $scene->says('/language');
    $offer = $scene->sent()[0]['reply_markup']['inline_keyboard'];
    expect(array_column(array_merge(...$offer), 'text'))->toBe(['English', 'አማርኛ'], 'French ships no words and has one text of six');

    $scene->presses('አማርኛ');
    $customer = DB::table('customers')->where('id', $scene->conversation()->customer_id)->first(['language', 'language_source']);
    expect($customer->language)->toBe('am')->and($customer->language_source)->toBe('customer')
        ->and($scene->sentTexts()[1])->toBe(__('telegram.bot.language_set', ['language' => 'አማርኛ'], 'am'))
        ->and(DB::table('audit_log')->where('action_key', 'customer.updated')->value('actor_type'))->toBe('customer');

    $scene->says('/start');
    expect($scene->sentTexts()[2])->toBe('AM greeting @BrandSupport');
});

it('FR-25 /language with one complete language: says so, and offers nothing to press', function (): void {
    $scene = BotScene::open('direct')->templates(sixTexts('EN'));
    trans('telegram.shipped', [], 'am');
    app('translator')->addLines(['telegram.shipped.greeting' => null], 'am');   // a language that lost its words
    $scene->says('/language');
    expect($scene->sent()[0]['text'])->toBe(__('telegram.bot.language_only_one', [], 'en'))->and($scene->sent()[0])->not->toHaveKey('reply_markup');
});

it('FR-05/BR-06: a business-only bot that is written to directly answers with the redirect, once for a burst, and the chat is stored', function (): void {
    $scene = BotScene::open('business')->templates(['redirect' => 'Please write to @BrandSupport.']);
    $scene->says('/start');
    $scene->says('Where is my money?');

    expect($scene->sentTexts())->toBe(['Please write to @BrandSupport.'])
        ->and(Ticket::query()->count())->toBe(0)
        ->and(Message::query()->where('direction', 'in')->count())->toBe(2);
});

it('BR-06: without a redirect text nobody is left in silence — the message goes to a person, as before', function (): void {
    $scene = BotScene::open('business');
    $scene->says('Where is my money?');
    expect(Ticket::query()->count())->toBe(1)->and($scene->mark('Where is my money?'))->toBeNull();
});

it('FR-05: a support account that sends through a direct-only bot is stored, and the admins hear of it once', function (): void {
    $scene = BotScene::open('direct');
    $admin = grantPermissions(App\Models\User::factory()->create(), ['telegram.bots.manage'], 'Fixture Bot Admin');
    $scene->says('Hello account', business: true);
    $scene->says('Hello again', business: true);

    expect(Message::query()->where('direction', 'in')->count())->toBe(2)
        ->and(DB::table('inbox_notifications')->where('user_id', $admin->identifier())->pluck('category')->all())->toBe(['notify.telegram.misconfigured_source']);
});

it('Doc 09 FR-13: words are never taken as a command, and "/start" in a business chat is an ordinary message', function (): void {
    $scene = BotScene::open('business')->templates(['greeting' => 'Hello']);
    $scene->says('/start', business: true);
    expect($scene->mark('/start'))->toBeNull()->and(Ticket::query()->count())->toBe(1);
});

it('NOTHING NEW for a company that set up nothing: an ordinary message behaves the same in every mode', function (string $mode, bool $business): void {
    $scene = BotScene::open($mode);
    foreach (['my deposit did not arrive', '5', 'menu'] as $text) {
        $scene->says($text, business: $business);
        expect($scene->mark($text))->toBeNull();
    }

    // Today's behaviour, unchanged: one ticket, one platform handoff text, nothing to press.
    expect(Ticket::query()->count())->toBe(1)
        ->and($scene->sent())->toHaveCount(1)
        ->and($scene->sent()[0]['text'])->toContain('A member of our team will be with you shortly')
        ->and($scene->sent()[0])->not->toHaveKey('reply_markup');
})->with([['business', true], ['hybrid', true], ['hybrid', false], ['direct', false], ['business', false]]);
