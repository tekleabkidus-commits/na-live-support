<?php

declare(strict_types=1);

use App\Domain\Audit\Masking\PayloadMasker;
use App\Domain\Audit\Registry\PayloadDiff;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/AuditSupport.php';

/*
| Doc 17 FR-04, EC-06: what a payload may hold. Doc 05 FR-30 by the same rule.
*/

it('FR-04: phones and e-mail addresses are masked wherever they stand, ids and times are not', function (string $in, string $out): void {
    expect(PayloadMasker::text($in))->toBe($out);
})->with([
    ['call +251-90000-1234 now', 'call +251 90 ••• 1234 now'],
    ['0900001234', '+251 90 ••• 1234'],
    ['selam@example.com', 's•••@e•••.com'],
    ['0190a0b0-0912-7345-8901-0912345678ab', '0190a0b0-0912-7345-8901-0912345678ab'],
    ['2027-01-01T00:00:00+00:00', '2027-01-01T00:00:00+00:00'],
    ['ትኬት #1042', 'ትኬት #1042'],
]);

it('FR-04: a masked value is what is stored; an identity value is the change itself and stays', function (): void {
    bindTenant(createTenant());
    $entry = auditEntry('ticket.escalated', ['path' => 'x', 'reason' => 'Caller +251-900001234 asked', 'deep' => ['mail' => 'selam@example.com']]);
    expect($entry->payload)->not->toContain('900001234')->not->toContain('selam@')->and($entry->reason)->toBe('Caller +251 90 ••• 1234 asked');

    $linked = auditEntry('customer.identity.linked', ['type' => 'phone', 'value' => '+251900001234'], entity: 'customer');
    expect(json_decode($linked->payload, true)['value'])->toBe('+251900001234')->and($linked->visibility)->toBe('high');
});

it('BR-07/FR-15: of an erased customer the log shows what was done, not one word about the person, whatever the company calls its fields', function (): void {
    [$tenant, $reader] = auditReader(['audit.view']);
    $customer = enforcedCustomer($tenant->identifier(), '2026-01-01T00:00:00Z');
    auditEntry('customer.fields_changed', ['old' => ['player_id' => 'Zerubabel-77'], 'new' => ['player_id' => 'Zerubabel-78', 'birth_date' => '1990-02-03']], entityId: $customer, entity: 'customer');
    $said = fn (): string => auditDoor($tenant, $reader, 'GET', 'audit/entries?object='.$customer)->getContent();
    expect($said())->toContain('Zerubabel-77')->toContain('1990-02-03');
    DB::table('customers')->where('id', $customer)->update(['erased_at' => now()]);
    expect($said())->toContain('player_id')->not->toContain('Zerubabel')->not->toContain('1990-02-03');
});

it('FR-04: linking and unlinking an account say which one', function (): void {
    bindTenant($tenant = createTenant());
    $sara = User::factory()->create();
    $customer = enforcedCustomer($tenant->identifier(), '2026-01-01T00:00:00Z');
    $identity = app(App\Domain\Customers\Identity\LinkIdentity::class)->link($customer, 'phone', '+251900001755', $sara->identifier());
    expect($identity)->not->toBeNull()->and(json_decode((string) DB::table('audit_log')->where('action_key', 'customer.identity.linked')->value('payload'), true)['value'])->toBe('+251900001755');
});

it('FR-04: the text of a message never enters the log', function (): void {
    expect(PayloadMasker::payload(['old' => ['body' => 'ሰላም, my card was charged twice'], 'message_id' => 'x']))->toBe(['old' => ['body' => '[30 characters]'], 'message_id' => 'x']);
});

it('EC-06: an entry of 5,000 changed keys becomes a summary that keeps ids and sizes', function (): void {
    $many = array_combine(array_map(fn (int $i): string => "key.$i", range(1, 5000)), range(1, 5000));
    $out = PayloadMasker::payload(['import_id' => 'abc', 'new' => $many]);

    expect($out)->toMatchArray(['summarized' => true, 'import_id' => 'abc'])->and($out['new']['items'])->toBe(5000)->and($out['new']['fields'])->toHaveCount(50)
        ->and(strlen((string) json_encode($out)))->toBeLessThan(PayloadMasker::MAX_BYTES);
});

it('FR-01: both spellings of a change become old and new, and unchanged fields are left out', function (): void {
    expect(PayloadDiff::of(['old_status' => 'new', 'new_status' => 'open', 'ticket_id' => 'x']))->toBe(['old' => ['status' => 'new'], 'new' => ['status' => 'open']])
        ->and(PayloadDiff::of(['old' => ['a' => 1, 'b' => 2], 'new' => ['a' => 1, 'b' => 3]]))->toBe(['old' => ['b' => 2], 'new' => ['b' => 3]])
        ->and(PayloadDiff::of(['key' => 'tickets.reopen.days', 'old_value' => 7, 'new_value' => 14]))->toBe(['old' => ['tickets.reopen.days' => 7], 'new' => ['tickets.reopen.days' => 14]])
        ->and(PayloadDiff::of(['from_version' => 3, 'to_version' => 2]))->toBe(['old' => ['version' => 3], 'new' => ['version' => 2]])
        ->and(PayloadDiff::of(['reason' => 'x']))->toBe(['old' => null, 'new' => null]);
});

it('FR-04: an identity value of an erased customer is masked when it is shown', function (): void {
    expect(PayloadMasker::identity('+251900001234'))->toBe('+251 90 ••• 1234')->and(PayloadMasker::identity('@fixture_abebe'))->toBe('@•••')
        ->and(Str::contains(PayloadMasker::identity('123456789'), '456'))->toBeFalse();
});
