<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Operations\Finding;
use App\Support\Operations\MessageChecks;
use App\Support\Rbac\CapabilityMapBuilder;
use App\Support\Tenancy\PlatformConnection;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\PlatformScene;
use Tests\Support\QuietPlatform;

/*
| Doc 09 FR-13, Doc 08 BR-03, Doc 18 FR-18 — two lines of `ops:doctor` about responsible gaming:
| a decision that was not carried out, and a company in which nobody may see the marks.
| They name companies and numbers. Whoever reads them may not learn who the customer is.
*/

beforeEach(fn () => QuietPlatform::start());

function gamblingHelp(string $name): Finding|string
{
    foreach (app(MessageChecks::class)->all() as $check) {
        if ($check->name === $name) {
            try {
                return ($check->probe)();
            } catch (Finding $finding) {
                return $finding;
            }
        }
    }

    throw new LogicException("no line {$name}");
}

function gamblingHelpStatus(string $name): string
{
    $said = gamblingHelp($name);

    return is_string($said) ? 'OK' : ($said->isProblem ? 'PROBLEM' : ($said->isOld ? 'OLD' : 'WARNING'));
}

/** @param array<string, mixed> $with */
function decidedOverride(PlatformScene $scene, int $minutesAgo, array $with = [], ?string $chat = null): string
{
    $chat ??= $scene->chat(['display_name' => 'Fixture Private Name']);

    return $scene->add('ai_decisions', $with + [
        'surface' => 'chatbot', 'task' => 'classify_message', 'provider' => 'none', 'model' => 'none', 'layer_hashes' => '{}', 'action' => 'rg_override',
        'conversation_id' => $chat, 'message_id' => $scene->customerWrites($chat, $minutesAgo), 'created_at' => PlatformScene::ago($minutesAgo),
    ]);
}

function flagLanded(PlatformScene $scene, string $decision, int $minutesAgo, string $action = 'set', bool $byAi = true): void
{
    $chat = PlatformScene::db()->table('ai_decisions')->where('id', $decision)->value('conversation_id');
    $customer = PlatformScene::db()->table('conversations')->where('id', $chat)->value('customer_id');
    $scene->add('rg_flag_history', ['customer_id' => $customer, 'action' => $action, 'reason' => 'fixture', 'created_at' => PlatformScene::ago($minutesAgo)]
        + ($byAi ? ['source' => 'ai', 'excerpt_ref' => json_encode(['decision_id' => $decision])] : ['source' => 'staff', 'actor_id' => $scene->agent()]));
    PlatformScene::db()->table('customers')->where('id', $customer)->update(['rg_flag' => $action === 'set']);
}

function ticketOfDecision(PlatformScene $scene, string $decision): void
{
    $scene->ticket((string) PlatformScene::db()->table('ai_decisions')->where('id', $decision)->value('conversation_id'), with: ['idempotency_key' => 'rg:'.$decision]);
}

it('gambling-help decisions: ', function (string $expected, Closure $play): void {
    PlatformScene::play(function (PlatformScene $scene) use ($expected, $play): void {
        $play($scene);
        expect(gamblingHelpStatus('gambling-help decisions'))->toBe($expected);
    });
})->with([
    'none' => ['OK', fn (PlatformScene $s) => $s->customerWrites($s->chat(), 60)],
    'mark and ticket are there' => ['OK', function (PlatformScene $s): void {
        $decision = decidedOverride($s, 60);
        flagLanded($s, $decision, 59);
        ticketOfDecision($s, $decision);
    }],
    'no mark after 6 minutes' => ['PROBLEM', fn (PlatformScene $s) => decidedOverride($s, 6)],
    'no mark after 4 minutes: the first try may still run' => ['OK', fn (PlatformScene $s) => decidedOverride($s, 4)],
    'no mark, and the chat has another ticket' => ['PROBLEM', function (PlatformScene $s): void {
        $chat = $s->chat();
        $s->ticket($chat);
        decidedOverride($s, 60, chat: $chat);
    }],
    'the customer is marked already, by another decision' => ['WARNING', function (PlatformScene $s): void {
        $chat = $s->chat();
        flagLanded($s, decidedOverride($s, 60, chat: $chat), 59);
        decidedOverride($s, 30, chat: $chat);
    }],
    'the mark is there and the ticket is not' => ['WARNING', fn (PlatformScene $s) => flagLanded($s, decidedOverride($s, 60), 59)],
    'a person took the mark away: no ticket is needed' => ['OK', function (PlatformScene $s): void {
        $decision = decidedOverride($s, 60);
        flagLanded($s, $decision, 59);
        flagLanded($s, $decision, 30, 'cleared', byAi: false);
    }],
    'a person marked the customer by hand, as the line asks' => ['WARNING', fn (PlatformScene $s) => flagLanded($s, decidedOverride($s, 60), 30, byAi: false)],
    'a person marked the customer by hand, and took it away again' => ['WARNING', function (PlatformScene $s): void {
        $decision = decidedOverride($s, 60);
        flagLanded($s, $decision, 40, byAi: false);
        flagLanded($s, $decision, 30, 'cleared', byAi: false);
    }],
    'the customer was marked and unmarked before this message' => ['PROBLEM', function (PlatformScene $s): void {
        $decision = decidedOverride($s, 60);
        flagLanded($s, $decision, 90, byAi: false);
        flagLanded($s, $decision, 80, 'cleared', byAi: false);
    }],
    'the customer was marked before this message, and a person took the mark away after it' => ['WARNING', function (PlatformScene $s): void {
        $decision = decidedOverride($s, 60);
        flagLanded($s, $decision, 90, byAi: false);
        flagLanded($s, $decision, 30, 'cleared', byAi: false);
    }],
    'the mark landed 8 days ago, was taken away, and the chat belongs to another profile now' => ['OK', function (PlatformScene $s): void {
        $decision = decidedOverride($s, 11520);
        flagLanded($s, $decision, 11519);
        flagLanded($s, $decision, 11400, 'cleared', byAi: false);
        PlatformScene::db()->table('conversations')->where('id', PlatformScene::db()->table('ai_decisions')->where('id', $decision)->value('conversation_id'))
            ->update(['customer_id' => PlatformScene::db()->table('conversations')->where('id', $s->chat())->value('customer_id')]);
    }],
    'no mark for 25 hours' => ['OLD', fn (PlatformScene $s) => decidedOverride($s, 1500)],
    'no mark for 8 days' => ['OLD', fn (PlatformScene $s) => decidedOverride($s, 11520)],
    'the mark landed 8 days ago' => ['OK', fn (PlatformScene $s) => flagLanded($s, decidedOverride($s, 11520), 11519)],
    'no mark for 40 days' => ['OK', fn (PlatformScene $s) => decidedOverride($s, 57600)],
    'an old one, and one of today' => ['PROBLEM', function (PlatformScene $s): void {
        decidedOverride($s, 1500);
        decidedOverride($s, 60);
    }],
    'an old one, and a mark without a ticket: nobody may be told that it is solved' => ['OLD', function (PlatformScene $s): void {
        decidedOverride($s, 1500);
        flagLanded($s, decidedOverride($s, 60), 59);
    }],
    'a paused company: nobody there can look' => ['PROBLEM', function (PlatformScene $s): void {
        decidedOverride($s, 60);
        $s->become('suspended');
    }],
    'a company that has left' => ['OK', function (PlatformScene $s): void {
        decidedOverride($s, 60);
        $s->become('suspended');
        $s->become('archived');
    }],
    'the message was only read again for a rule' => ['OK', fn (PlatformScene $s) => decidedOverride($s, 60, ['request_payload' => '{"refresh":true}'])],
    'another decision' => ['OK', fn (PlatformScene $s) => decidedOverride($s, 60, ['action' => 'handoff_path'])],
]);

it('names companies and numbers, each age apart, and never the customer or the chat', function (): void {
    PlatformScene::play(function (PlatformScene $scene): void {
        $paused = PlatformScene::company();
        $landed = decidedOverride($scene, 60);
        flagLanded($scene, $landed, 59);
        $ids = [decidedOverride($scene, 60), decidedOverride($scene, 90), decidedOverride($scene, 1500), decidedOverride($scene, 11520), decidedOverride($scene, 11530), decidedOverride($paused, 60), $landed];
        $paused->become('suspended');

        $said = gamblingHelp('gambling-help decisions');
        expect($said)->toBeInstanceOf(Finding::class)
            ->and($said->mark)->toBe(3)->and($said->isCount)->toBeTrue()
            ->and($said->getMessage())->toContain("{$scene->company} (2)")->toContain("{$paused->company}, paused (1)")
            ->toContain("Older ones of the last 7 days: {$scene->company} (1).")
            ->toContain("Even older: {$scene->company} (2).")
            ->toContain("Marked now or earlier, but without a ticket for the gambling-help team: {$scene->company} (1).")
            ->toContain('Switch on the repair for messages without a ticket')->not->toContain('/admin/ai/decisions')
            ->not->toContain('Private Name');
        foreach ($ids as $id) {
            $row = PlatformScene::db()->table('ai_decisions')->where('id', $id)->first(['conversation_id', 'message_id']);
            expect($said->getMessage())->not->toContain($id)->not->toContain((string) $row->conversation_id)->not->toContain((string) $row->message_id);
        }
    });
});

it('says what is true and what helps: a mark that was taken away, and a customer or chat the repair leaves alone', function (): void {
    PlatformScene::play(function (PlatformScene $scene): void {
        $decision = decidedOverride($scene, 60);
        flagLanded($scene, $decision, 40, byAi: false);
        flagLanded($scene, $decision, 30, 'cleared', byAi: false);
        expect(gamblingHelp('gambling-help decisions')->getMessage())->toStartWith('Every such customer is marked, or was marked and a person took the mark away.');

        decidedOverride($scene, 60, chat: $scene->chat(['blocked' => true]));
        expect(gamblingHelp('gambling-help decisions')->getMessage())->toContain('when the customer or the chat is blocked, ask the developer');
    });
});

/**
 * @param  array<string, mixed>  $with
 * @param  array<string, mixed>  $override
 */
function helper(PlatformScene $scene, bool $roleHasKey, array $with = [], ?string $effect = null, array $override = [], ?string $customers = 'All'): string
{
    $user = $scene->agent(with: $with + ['password_set_at' => PlatformScene::ago(60)]);
    PlatformScene::db()->table('roles')->where('id', PlatformScene::db()->table('users')->where('id', $user)->value('role_id'))
        ->update(['permissions' => json_encode($roleHasKey ? ['tickets.view', 'customers.rg_flag.view'] : ['tickets.view', 'customers.rg_flag.set']), 'scopes' => json_encode($customers === null ? ['tickets' => 'All'] : ['customers' => $customers])]);
    if ($effect !== null) {
        $scene->add('user_permission_overrides', $override + ['user_id' => $user, 'permission' => 'customers.rg_flag.view', 'effect' => $effect, 'granted_by' => $user, 'reason' => 'fixture']);
    }

    return $user;
}

/** May this active person see the marks, by CapabilityMapBuilder? It reads the rows of the scene. */
function decidesTheSame(PlatformScene $scene, string $userId): bool
{
    $before = DB::getDefaultConnection();
    DB::setDefaultConnection(PlatformConnection::NAME);
    app(TenantContext::class)->bind($scene->tenantId, ResolutionSource::Console);
    try {
        $user = User::query()->findOrFail($userId);

        return ! $user->isDisabled() && $user->getAttribute('password_set_at') !== null && $user->getAttribute('service_account_at') === null
            && ($map = app(CapabilityMapBuilder::class)->build($user))->allows('customers.rg_flag.view') && $map->scopeFor('customers') !== null;
    } finally {
        app(TenantContext::class)->clear();
        DB::setDefaultConnection($before);
    }
}

it('people for gambling help: ', function (string $expected, Closure $play): void {
    PlatformScene::play(function (PlatformScene $scene) use ($expected, $play): void {
        $user = $play($scene);
        expect(str_contains(($said = gamblingHelp('people for gambling help')) instanceof Finding ? $said->getMessage() : '', $scene->company) ? 'WARNING' : 'OK')->toBe($expected);
        if ($said instanceof Finding) {
            expect($said->isProblem)->toBeFalse()->and($said->isOld)->toBeFalse();
        }

        // The same answer as the code that decides at every door, about the same rows.
        if (is_string($user)) {
            expect(decidesTheSame($scene, $user))->toBe($expected === 'OK');
        }
    });
})->with([
    'nobody works there' => ['WARNING', fn (PlatformScene $s) => null],
    'the role gives it' => ['OK', fn (PlatformScene $s) => helper($s, true)],
    'the role gives only the other key' => ['WARNING', fn (PlatformScene $s) => helper($s, false)],
    'a personal grant gives it' => ['OK', fn (PlatformScene $s) => helper($s, false, effect: 'allow')],
    'a personal grant for some more hours' => ['OK', fn (PlatformScene $s) => helper($s, false, effect: 'allow', override: ['expires_at' => PlatformScene::ago(-60)])],
    'the personal grant is over' => ['WARNING', fn (PlatformScene $s) => helper($s, false, effect: 'allow', override: ['expires_at' => PlatformScene::ago(1)])],
    'the personal grant was taken back' => ['WARNING', fn (PlatformScene $s) => helper($s, false, effect: 'allow', override: ['revoked_at' => PlatformScene::ago(1)])],
    'the role reaches only the customers of the own tickets' => ['OK', fn (PlatformScene $s) => helper($s, true, customers: 'Own')],
    'the role reaches no customer at all' => ['WARNING', fn (PlatformScene $s) => helper($s, true, customers: null)],
    'a personal grant, and the role reaches no customer at all' => ['WARNING', fn (PlatformScene $s) => helper($s, false, effect: 'allow', customers: null)],
    'a personal no beats the role' => ['WARNING', fn (PlatformScene $s) => helper($s, true, effect: 'deny')],
    'a personal no that is over' => ['OK', fn (PlatformScene $s) => helper($s, true, effect: 'deny', override: ['expires_at' => PlatformScene::ago(1)])],
    'the person is switched off' => ['WARNING', fn (PlatformScene $s) => helper($s, true, ['disabled_at' => PlatformScene::ago(1)])],
    'the person is only invited' => ['WARNING', fn (PlatformScene $s) => helper($s, true, ['password_set_at' => null])],
    'it is a machine' => ['WARNING', fn (PlatformScene $s) => helper($s, true, ['service_account_at' => PlatformScene::ago(1)])],
    'the role was deleted' => ['WARNING', function (PlatformScene $s): string {
        $user = helper($s, true);
        PlatformScene::db()->table('roles')->where('tenant_id', $s->tenantId)->update(['deleted_at' => PlatformScene::ago(1)]);

        return $user;
    }],
    'one of two people' => ['OK', function (PlatformScene $s): string {
        helper($s, false);

        return helper($s, true);
    }],
    'a paused company: nobody can sign in anyway' => ['OK', function (PlatformScene $s): ?string {
        $s->become('suspended');

        return null;
    }],
]);
