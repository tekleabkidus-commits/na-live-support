<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Macros\MacroWriter;
use App\Models\MessageUpload;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 07 FR-18 + Doc 12 FR-14, BR-04 — one reply that has files and a macro
|--------------------------------------------------------------------------
*/

it('the text and the file go out, the macro\'s step is done once, and the same send again repeats nothing', function (): void {
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    activateTenant($tenant);
    registerFakeChannel();
    app(ListProjector::class)->recomputeTicket($ticket->identifier());
    $agent = asTenant($tenant, fn (): User => grantAllPermissions(User::factory()->create()));
    bindTenant($tenant);
    $macro = app(MacroWriter::class)->create(['name' => 'Receipt', 'scope' => 'tenant', 'body' => 'x', 'bundled_actions' => [['type' => 'set_priority', 'value' => 'high']]], $agent->identifier());
    $file = MessageUpload::query()->create([
        'id' => (string) Str::uuid7(), 'conversation_id' => $conversation->identifier(), 'user_id' => $agent->identifier(), 'client_key' => 'fixture',
        'storage_key' => 't/'.$tenant->identifier().'/fixture.pdf', 'kind' => 'document', 'mime' => 'application/pdf', 'bytes' => 3, 'file_name' => 'receipt.pdf',
    ])->identifier();
    $send = ['body' => 'Your receipt', 'files' => [$file], 'macros' => [$macro], 'ticket_id' => $ticket->identifier(), 'idempotency_key' => 'fixture-both'];
    $reply = fn (array $change = []) => $this->actingAs($agent, 'staff')->postJson('https://localhost/inbox/thread/'.$conversation->identifier().'/reply', $change + $send);

    $reply(['body' => 'Your {{custom.receipt}}'])->assertStatus(422)->assertJsonPath('code', 'blank_variable');
    $reply()->assertCreated()->assertJsonPath('macro_actions.0.outcome', 'applied');
    $reply()->assertCreated()->assertJsonPath('replayed', true)->assertJsonPath('macro_actions.0.outcome', 'check');
    $reply(['files' => [(string) Str::uuid7()]])->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused');

    asTenant($tenant, function () use ($conversation, $ticket): void {
        $out = DB::table('messages')->where('conversation_id', $conversation->identifier())->where('direction', 'out')->get();
        expect($out)->toHaveCount(1)->and($out[0]->kind)->toBe('document')->and($out[0]->body)->toBe('Your receipt')
            ->and($ticket->fresh()->priority)->toBe('high');
    });
});
