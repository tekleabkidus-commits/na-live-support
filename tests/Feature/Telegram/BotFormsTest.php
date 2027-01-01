<?php

declare(strict_types=1);

use App\Domain\Forms\FormPublisher;
use App\Domain\Forms\FormWriter;
use App\Models\Ticket;
use App\Support\Cache\TenantCache;
use Illuminate\Support\Facades\DB;
use Tests\Support\Telegram\BotScene;

/*
|--------------------------------------------------------------------------
| Doc 12 FR-20/FR-21, SS-03, FS-04 — a form in the chat, from the menu button to the ticket
|--------------------------------------------------------------------------
*/

/** A menu with one button that opens this form. @return array{0: BotScene, 1: string, 2: string} scene, form id, department id */
function sceneWithForm(string $mode, ?array $fields = null, array $completion = ['route_tag' => 'deposit-issue', 'tags' => ['deposit-issue', 'from-telegram'], 'priority' => 'high']): array
{
    $scene = BotScene::open($mode);
    $author = grantAllPermissions(ticketActor([]))->identifier();
    $department = (string) Str::uuid7();
    DB::table('departments')->insert(['id' => $department, 'tenant_id' => $scene->bot->tenant_id, 'name' => '{"en": "Fixture Deposits"}', 'slug' => 'fixture-deposits']);

    $label = static fn (string $text): array => ['en' => $text, 'am' => 'አማ '.$text];
    $fields ??= [
        ['key' => 'method', 'type' => 'radio', 'required' => true, 'label' => $label('Which way did you pay?'), 'options' => [
            ['value' => 'telebirr', 'label' => $label('telebirr')], ['value' => 'bank', 'label' => $label('Bank transfer')],
        ]],
        ['key' => 'amount', 'type' => 'number', 'required' => true, 'label' => $label('How much?')],
        ['key' => 'note', 'type' => 'text', 'required' => false, 'label' => $label('Anything else?')],
    ];
    $formId = app(FormWriter::class)->create(['name' => 'Fixture deposit form', 'entity_bindings' => ['department_id' => $department]], $author);
    app(FormPublisher::class)->publish($formId, ['languages' => ['en', 'am'], 'steps' => [['key' => 'one', 'title' => $label('Payment'), 'fields' => $fields]], 'completion' => $completion], $author);

    $scene->menu([['row' => 1, 'buttons' => [['label' => 'My deposit', 'target_key' => 'deposit']]]]);
    $scene->target('deposit', 'form', $formId);

    return [$scene, $formId, $department];
}

function formData(): array
{
    return json_decode((string) DB::table('tickets')->value('form_data'), true);
}

it('FR-21 in the bot\'s own chat: one question for each message, choices as buttons, and ONE ticket with the answers at the end', function (): void {
    [$scene, $formId, $department] = sceneWithForm('direct');
    $scene->templates(['handoff' => 'Thank you, a person looks at it.']);

    $scene->says('My deposit');
    $first = $scene->sent()[0];
    expect($first['text'])->toBe('Which way did you pay?')
        ->and(array_column(array_merge(...$first['reply_markup']['inline_keyboard']), 'text'))->toBe(['telebirr', 'Bank transfer']);

    $scene->presses('Bank transfer');
    expect($scene->sentTexts()[1])->toBe('How much?');
    $scene->says('2500');           // an amount, not the 2500th choice
    expect($scene->sentTexts()[2])->toBe('Anything else?');
    expect(Ticket::query()->count())->toBe(0);
    $scene->presses(__('telegram.bot.form_skip', [], 'en'));

    $ticket = Ticket::query()->sole();
    expect(formData())->toMatchArray(['answers' => ['method' => 'bank', 'amount' => '2500', 'note' => ''], 'complete' => true])
        ->and($ticket->department_id)->toBe($department)
        ->and($ticket->priority)->toBe('high')
        ->and($scene->sentTexts()[3])->toEndWith('Thank you, a person looks at it.')
        ->and($scene->sent())->toHaveCount(4)
        ->and(DB::table('form_flow_checkpoints')->where('form_id', $formId)->value('outcome'))->toBe('completed')
        ->and(app(App\Domain\Tickets\Tags\TicketTags::class)->tagsOf($ticket))->toEqualCanonicalizing(['deposit-issue', 'from-telegram'])
        ->and(DB::table('events')->where('name', 'form.submitted')->count())->toBe(1);

    // Every event once more, as the queue may do: nothing new (C-09).
    foreach (['message.received', 'telegram.handoff_requested'] as $name) {
        $scene->redeliver($name);
    }
    expect(Ticket::query()->count())->toBe(1)->and($scene->sent())->toHaveCount(4)
        ->and(DB::table('outbox')->where('name', 'form.submitted')->count())->toBe(1);
});

it('FR-21 on a business account: the same form as numbered text, in the customer\'s language', function (): void {
    [$scene] = sceneWithForm('business');
    $scene->says('ሰላም', business: true);       // an ordinary message first, in Amharic: a person has it
    $scene->says('/menu', business: true);
    $scene->says('1', business: true);
    $question = collect($scene->sentTexts())->last();
    expect($question)->toBe("አማ Which way did you pay?\n\n1. አማ telebirr\n2. አማ Bank transfer\n\n".__('workflow.flow.choose_number', [], 'am'));
    $scene->says('2', business: true);
    $scene->says('2', business: true);          // the amount is 2, and no choice
    expect(collect($scene->sentTexts())->last())->toContain('አማ Anything else?')->toContain(__('telegram.bot.form_skip_hint', ['sign' => '-'], 'am'));
    $scene->says('-', business: true);

    // The ticket was open already: the answers join it, and nobody opens a second one (Doc 04 BR-05).
    $ticket = Ticket::query()->sole();
    expect(formData()['answers'])->toBe(['note' => '', 'amount' => '2', 'method' => 'bank'])
        ->and(collect($scene->sentTexts())->last())->toBe(__('telegram.bot.form_added', ['number' => $ticket->number], 'am'))
        ->and(array_filter($scene->sent(), static fn (array $send): bool => isset($send['reply_markup'])))->toBe([]);
});

it('FR-21: a wrong answer is asked again, three times, and then a person is offered', function (): void {
    [$scene] = sceneWithForm('direct');
    $scene->says('My deposit');
    $scene->presses('telebirr');
    foreach (['a lot', 'very much', 'I do not know'] as $answer) {
        $scene->says($answer);
    }
    $texts = array_slice($scene->sentTexts(), 2);
    expect($texts[0])->toBe(__('workflow.flow.retry', [], 'en')."\n\nHow much?")->and($texts[1])->toBe($texts[0])
        ->and($texts[2])->toStartWith(__('workflow.flow.offer_human', [], 'en'));

    $scene->presses(__('telegram.bot.talk_to_person', [], 'en'));
    expect(formData())->toMatchArray(['answers' => ['method' => 'telebirr'], 'complete' => false])
        ->and(app(App\Domain\Tickets\Tags\TicketTags::class)->tagsOf(Ticket::query()->sole()))->toBe([], 'the tags of a finished form belong to a finished form');
});

it('SS-03: /human in the middle keeps what was filled in, on a business account too', function (string $mode, bool $business): void {
    [$scene] = sceneWithForm($mode);
    if ($business) {
        $scene->says('/menu', business: true);
        $scene->says('1', business: true);
        $scene->says('1', business: true);
    } else {
        $scene->says('My deposit');
        $scene->says('telebirr');               // typed instead of pressed
    }
    $scene->says('/human', business: $business);

    expect(Ticket::query()->count())->toBe(1)
        ->and(formData())->toMatchArray(['answers' => ['method' => 'telebirr'], 'complete' => false])
        ->and(DB::table('form_flow_checkpoints')->value('outcome'))->toBe('handed_off');
})->with([['direct', false], ['business', true]]);

it('FS-04: the working copy is lost in the middle — the flow goes on from the checkpoint, and says so', function (): void {
    [$scene] = sceneWithForm('direct');
    $scene->says('My deposit');
    $scene->presses('telebirr');
    app(TenantCache::class)->forget('flow:'.$scene->conversation()->identifier());
    $scene->says('300');
    expect($scene->sentTexts()[2])->toStartWith(__('workflow.flow.resumed_recap', [], 'en'))->toContain('Which way did you pay?');
});

it('C-09: a message that comes twice is one answer; two messages at once do not fill two questions', function (): void {
    [$scene] = sceneWithForm('direct', [
        ['key' => 'a', 'type' => 'text', 'required' => true, 'label' => ['en' => 'First?', 'am' => '1?']],
        ['key' => 'b', 'type' => 'text', 'required' => true, 'label' => ['en' => 'Second?', 'am' => '2?']],
    ]);
    $scene->says('My deposit');
    $scene->saysAtOnce('one', 'and more words');
    $scene->redeliver('message.received');
    expect($scene->sentTexts())->toBe(['First?', 'Second?']);
    $scene->says('two');
    expect(formData()['answers'])->toBe(['a' => 'one', 'b' => 'two']);
});

it('C-09: the job dies after the answer was understood and before it was saved — the second try still asks the next question', function (): void {
    [$scene] = sceneWithForm('direct', [
        ['key' => 'a', 'type' => 'text', 'required' => true, 'label' => ['en' => 'First?', 'am' => '1?']],
        ['key' => 'b', 'type' => 'text', 'required' => true, 'label' => ['en' => 'Second?', 'am' => '2?']],
    ]);
    $scene->says('My deposit');
    $scene->loses('one');
    $answer = DB::table('messages')->where('body', 'one')->value('id');
    $turn = app(App\Domain\Telegram\Direct\BotTurn::class);

    DB::beginTransaction();
    $turn->answer($answer);
    DB::rollBack();
    $turn->answer($answer);

    expect(DB::table('messages')->where('direction', 'out')->orderBy('created_at')->pluck('body')->all())->toBe(['First?', 'Second?']);
    $scene->says('two');
    expect(formData()['answers'])->toBe(['a' => 'one', 'b' => 'two']);
});

it('FR-07: the job of the newer message runs first — what came before is answered first, and once', function (): void {
    [$scene] = sceneWithForm('direct', [
        ['key' => 'a', 'type' => 'text', 'required' => true, 'label' => ['en' => 'First?', 'am' => '1?']],
        ['key' => 'b', 'type' => 'text', 'required' => true, 'label' => ['en' => 'Second?', 'am' => '2?']],
    ]);
    $scene->loses('/start');
    $scene->loses('/menu');
    $scene->loses('My deposit');
    $newest = DB::table('messages')->where('body', 'My deposit')->value('id');
    app(App\Domain\Telegram\Direct\BotTurn::class)->answer($newest);
    $scene->settle();
    expect($scene->sentTexts())->toBe(['Hello Fixture. How can we help you today?', __('telegram.bot.menu', [], 'en'), 'First?'])
        ->and($scene->mark('/start')['done'])->toBeTrue();
});

it('FR-21: a photo answers a file question; the form holds which message brought it', function (): void {
    [$scene] = sceneWithForm('direct', [['key' => 'shot', 'type' => 'file', 'required' => false, 'label' => ['en' => 'Screenshot', 'am' => 'ስእል']]]);
    $scene->says('My deposit');
    expect($scene->sentTexts()[0])->toContain(__('telegram.bot.form_file', [], 'en'));
    $scene->says('', more: ['photo' => [['file_id' => 'fixture-file', 'file_unique_id' => 'u', 'width' => 10, 'height' => 10, 'file_size' => 100]]]);
    $photo = DB::table('messages')->where('kind', 'photo')->value('id');
    expect(formData()['answers'])->toBe(['shot' => 'message:'.$photo]);
});

it('FR-20: a choice may be left out, a tick is yes or no, and a custom field speaks its own words, not its key', function (): void {
    $scene = BotScene::open('direct');
    $author = grantAllPermissions(ticketActor([]))->identifier();
    app(App\Domain\Fields\DefinitionWriter::class)->create(['entity' => 'ticket', 'key' => 'betting_shop', 'label' => ['en' => 'Which shop?', 'am' => 'የትኛው ሱቅ?'], 'type' => 'dropdown',
        'options' => [['value' => 'bole', 'label' => ['en' => 'Bole', 'am' => 'ቦሌ']], ['value' => 'piassa', 'label' => ['en' => 'Piassa', 'am' => 'ፒያሳ']]]], $author);
    $formId = app(FormWriter::class)->create(['name' => 'Fixture shop form'], $author);
    app(FormPublisher::class)->publish($formId, ['languages' => ['en', 'am'], 'steps' => [['key' => 'one', 'title' => ['en' => 'Shop', 'am' => 'ሱቅ'], 'fields' => [
        ['ref' => 'betting_shop', 'required' => false],
        ['key' => 'again', 'type' => 'checkbox', 'required' => true, 'label' => ['en' => 'Did it happen before?', 'am' => 'ከዚህ በፊት?']],
        ['key' => 'color', 'type' => 'radio', 'required' => false, 'label' => ['en' => 'Color?', 'am' => 'ቀለም?'], 'options' => [['value' => 'red', 'label' => ['en' => 'Red', 'am' => 'ቀይ']]]],
    ]]]], $author);
    $scene->menu([['row' => 1, 'buttons' => [['label' => 'Shop', 'target_key' => 'shop']]]]);
    $scene->target('shop', 'form', $formId);

    $scene->says('Shop');
    expect($scene->sentTexts()[0])->toBe('Which shop?');
    $scene->presses('Piassa');
    expect($scene->sentTexts()[1])->toBe('Did it happen before?');
    $scene->presses('No');
    expect($scene->sentTexts()[2])->toBe('Color?');
    $scene->presses(__('telegram.bot.form_skip', [], 'en'));
    expect(formData()['answers'])->toEqual(['betting_shop' => 'piassa', 'again' => false, 'color' => '']);
});

it('leaving the form: the menu ends it without a ticket, and later words are ordinary again; an unpublished form says so', function (): void {
    [$scene, $formId] = sceneWithForm('direct');
    $scene->says('My deposit');
    $scene->says('/menu');
    expect(DB::table('form_flow_checkpoints')->value('outcome'))->toBe('abandoned')->and(Ticket::query()->count())->toBe(0);

    DB::table('forms')->where('id', $formId)->update(['active' => false]);
    $scene->says('My deposit');
    expect(collect($scene->sentTexts())->last())->toBe(__('telegram.bot.unavailable', [], 'en'));

    $scene->says('telebirr');
    expect($scene->mark('telebirr'))->toBeNull()->and(Ticket::query()->count())->toBe(1);
});

it('a finished form does not open an old solved ticket: it is new work', function (): void {
    [$scene] = sceneWithForm('direct', [['key' => 'a', 'type' => 'text', 'required' => true, 'label' => ['en' => 'First?', 'am' => '1?']]]);
    $scene->says('/human');
    $old = Ticket::query()->sole();
    $scene->resolve($old);
    $scene->says('My deposit');
    $scene->says('It is a new problem');
    expect($old->refresh()->status)->toBe('resolved')->and(Ticket::query()->count())->toBe(2);
});
