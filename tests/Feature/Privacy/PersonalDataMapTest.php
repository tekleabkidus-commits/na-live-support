<?php

declare(strict_types=1);

use App\Domain\Conversations\Privacy\EraseFiles;
use App\Domain\Privacy\Erasure\ErasureHooks;
use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TableErasure;
use App\Domain\Privacy\Erasure\TableStep;
use App\Support\Events\EventCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Doc 17 FR-15, T-05: an erasure that forgets a table is worse than none. Every table of the
| system is classified once, and what is called "erased" is erased by a stage.
*/

it('T-05: every table of the database is classified exactly once', function (): void {
    $map = require base_path('registries/personal-data.php');
    $named = [...$map['erased'], ...array_keys($map['kept']), ...$map['none']];
    $tables = array_column(DB::select("SELECT c.relname FROM pg_class c WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p') AND NOT c.relispartition"), 'relname');

    expect(array_diff($tables, $named))->toBe([], 'say in registries/personal-data.php whether these can hold something about a customer')
        ->and(array_diff($named, $tables))->toBe([], 'these tables do not exist (any more)')
        ->and(array_unique($named))->toHaveCount(count($named))
        ->and(array_filter($map['kept'], static fn (string $why): bool => strlen($why) < 20))->toBe([]);
});

it('T-05: what is called "erased" is in a stage, and what a stage touches is called "erased"', function (): void {
    $scope = new ErasureScope((string) Str::uuid7(), ['customers' => [], 'conversations' => [], 'held' => [], 'full' => true, 'before' => null, 'label' => 'x', 'phones' => ['1'], 'chats' => [['channel' => 'webchat', 'ref' => 'r', 'chat' => 'visitor-1', 'held' => false]]], DB::connection());
    $touched = [];
    foreach (app(ErasureHooks::class)->all() as $hook) {
        if ($hook instanceof TableErasure) {
            $steps = (fn (): array => $this->steps($scope))->call($hook);
            array_push($touched, ...array_map(static fn (TableStep $s): string => $s->table, $steps));
        }
    }
    $places = (new ReflectionClassConstant(EraseFiles::class, 'PLACES'))->getValue();
    array_push($touched, 'subject_exports', 'report_exports', 'failed_jobs', 'message_uploads', ...array_column($places, 0)); // EraseCopies, the queue's own list in EraseMessages, EraseFiles

    expect(array_values(array_unique($touched)))->toEqualCanonicalizing((require base_path('registries/personal-data.php'))['erased']);
});

it('T-05: a column that points at a customer, a chat or a ticket, or holds a phone number, is not called "none" without a look', function (): void {
    $map = require base_path('registries/personal-data.php');
    // Looked at by hand: ids and states only. A new table with such a column has to be looked at as well.
    $looked = ['ticket_followers', 'ticket_message_anchors', 'ticket_bulk_job_items', 'routing_decisions', 'rescue_flags', 'sla_instances', 'inbox_read_markers', 'telegram_business_connections', 'report_facts', 'report_wait_estimates', 'notification_profiles']; // a phone of staff
    $columns = DB::select("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = 'public' AND column_name ~ '(customer_id|conversation_id|ticket_id|chat_id|visitor|phone|msisdn)$'");
    $pointing = array_filter(array_column($columns, 'table_name'), static fn (string $t): bool => in_array($t, $map['none'], true));

    expect(array_values(array_diff($pointing, $looked)))->toBe([]);
});

it('T-05: every field of every event is named: it can hold somebody\'s words, or it cannot', function (): void {
    ['event_words' => $words, 'event_codes' => $codes] = require base_path('registries/personal-data.php');
    // These names mean free text in one event and a code in another, so each event is looked at by itself.
    $ambiguous = ['reason', 'comment', 'note', 'text', 'body', 'name', 'label', 'value', 'message', 'phone', 'email', 'external_chat_id'];
    $unnamed = $used = [];
    foreach (EventCatalog::EVENTS as $event => $definition) {
        foreach ($definition['payload'] as $field) {
            if (($words[$event] ?? null) === $field || (str_ends_with($field, '_id') && ! in_array($field, $ambiguous, true))) {
                continue;
            }
            $known = array_intersect([$field, "{$event}.{$field}"], $codes);
            $known === [] ? $unnamed[] = "{$event}.{$field}" : array_push($used, ...$known);
        }
    }

    expect($unnamed)->toBe([], 'say in registries/personal-data.php whether these fields can hold somebody\'s words (event_words) or not (event_codes)')
        ->and(array_values(array_diff($codes, $used)))->toBe([], 'no event has these fields (any more)')
        ->and(array_intersect($codes, $ambiguous))->toBe([])
        ->and(array_diff_key($words, EventCatalog::EVENTS))->toBe([]);
    foreach ($words as $event => $field) {
        // Without an id of the person, a chat or a ticket beside it, the erasure could not tell whose words they are.
        expect(EventCatalog::EVENTS[$event]['payload'])->toContain($field)
            ->and(array_intersect(['customer_id', 'conversation_id', 'ticket_id', 'survey_id', 'external_chat_id'], EventCatalog::EVENTS[$event]['payload']))->not->toBe([]);
    }
});

it('FR-15: every stage, kind of data, kept record and refusal has its words in both languages', function (): void {
    foreach (['en', 'am'] as $language) {
        $t = require base_path("lang/{$language}/privacy.php");
        foreach (app(ErasureHooks::class)->all() as $stage => $hook) {
            expect($t['stage'])->toHaveKey($stage);
            $scope = new ErasureScope((string) Str::uuid7(), ['customers' => [], 'conversations' => [], 'held' => [], 'full' => true, 'before' => null, 'label' => 'x', 'phones' => ['1'], 'chats' => [['channel' => 'webchat', 'ref' => 'r', 'chat' => 'visitor-1', 'held' => false]]], DB::connection());
            if ($hook instanceof TableErasure) {
                foreach ((fn (): array => $this->steps($scope))->call($hook) as $step) {
                    expect($t['class'])->toHaveKey($step->class);
                }
            }
        }
        expect($t['class'])->toHaveKeys(['files', 'failed_jobs', 'search_entries', 'packages'])->and(array_keys($t['kept']))->toBe(array_keys(App\Domain\Privacy\Erasure\ErasurePlanner::KEPT));
        $refusals = [];
        foreach ((new Symfony\Component\Finder\Finder)->files()->in(app_path())->name('*.php')->contains('ErasureRefused::because') as $file) {
            preg_match_all("/ErasureRefused::because\\('([a-z_]+)'/", $file->getContents(), $m);
            array_push($refusals, ...$m[1]);
        }
        expect($t['error'])->toHaveKeys(array_filter($refusals, static fn (string $r): bool => ! str_ends_with($r, '_')));
    }
});
