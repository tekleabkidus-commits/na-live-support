<?php

declare(strict_types=1);

use App\Domain\Ai\DecisionLog\OutcomeEnrichment;
use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Customers\Profile\CustomerProfile;
use App\Domain\Hours\CalendarWriter;
use App\Domain\Org\Membership\DepartmentAccess;
use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Store\Rhythm;
use App\Domain\Reports\Store\Sampler;
use App\Domain\Webchat\Designer\WidgetDesigner;
use App\Jobs\Reports\ReportTouchConsumer;
use App\Models\Widget;
use App\Support\Events\OutboxRelay;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 FR-04, NFR-06, EC-04, EC-09 — what is changed today and what was counted yesterday
|--------------------------------------------------------------------------
|
| Much of what a number is made of can be changed later: a customer's language, a price, somebody's department, the opening
| hours. Each change either belongs to its own time and leaves the past alone, or belongs to everything, and then all of it is
| counted again. In neither case may the nightly check raise the alarm: an alarm for nothing is soon an alarm for nobody.
|
*/

/** Lets the change be heard as in the living system: the outbox, the events, the consumer, the count. */
function hearOut(GoldenScene $scene): void
{
    commitFixtures();
    $known = DB::table('events')->pluck('id')->all();
    Queue::fake();
    asPlatformWorker(static fn (): int => app(OutboxRelay::class)->relayBatch(1000));
    bindTenant($scene->tenant);
    foreach (DB::table('events')->whereNotIn('id', $known)->orderBy('id')->pluck('id') as $id) {
        app()->call([new ReportTouchConsumer($id), 'handle']);
    }
    app(Rhythm::class)->look();
    $scene->count();
}

function valueOf(GoldenScene $scene, string $metric, array $filters = []): ?float
{
    return app(MetricQuery::class)->total($metric, $scene->range(), ReportFilters::from($filters), $scene->viewer())->value;
}

it('raises no alarm after a change of today, and counts all of it in the new way or none of it (NFR-06)', function (Closure $change, string $metric, array $filters, float $before, float $after): void {
    GoldenScene::run(function (GoldenScene $scene) use ($change, $metric, $filters, $before, $after): void {
        app(Rhythm::class)->look(); // the last hour's
        $scene->count();
        expect(app(Sampler::class)->check(1000, 100_000)['drifted'])->toBe(0)->and(round((float) valueOf($scene, $metric, $filters), 4))->toBe($before);

        $change($scene);
        hearOut($scene);

        $check = app(Sampler::class)->check(1000, 100_000);
        expect($check['drifted'])->toBe(0, (string) DB::table('report_checks')->orderByDesc('ran_at')->value('details'))
            ->and(round((float) valueOf($scene, $metric, $filters), 4))->toBe($after);
    });
})->with([
    'the language of a customer, which stands on all of their work' => [
        static fn (GoldenScene $scene) => app(CustomerProfile::class)->update((string) DB::table('tickets')->where('id', $scene->week->tickets['two']->id)->value('customer_id'), ['language' => 'om'], $scene->boss->identifier()),
        'tickets.created', ['language' => ['om']], 0.0, 1.0,
    ],
    'two customers who are one: the second did come back' => [
        static function (GoldenScene $scene): void {
            $of = static fn (string $ticket): string => (string) DB::table('tickets')->where('id', $scene->week->tickets[$ticket]->id)->value('customer_id');
            app(CustomerMerge::class)->execute($of('two'), $of('seven'), [], 'the same person', $scene->boss->identifier());
        },
        'customers.repeats', [], 2.0, 3.0,
    ],
    'the price of the AI' => [
        static function (): void {
            $card = app(SettingsRepository::class)->get('ai.rate_card');
            assert(is_array($card));
            app(SettingsRepository::class)->set('ai.rate_card', array_map(static fn (array $rates): array => ['input_per_1k' => 2 * $rates['input_per_1k'], 'output_per_1k' => 2 * $rates['output_per_1k']] + $rates, $card), tenantSurface: false);
        },
        'ai.cost', [], 5.0, 10.0,
    ],
    'how long the AI answers for its answer' => [
        static fn () => app(SettingsRepository::class)->set('tickets.reopen.days', 1),
        'ai.reopen_rate', [], 50.0, 0.0,
    ],
    'what became of an AI text, which no event tells' => [
        static function (): void {
            $id = DB::table('ai_decisions')->where('outcome', 'resolved')->whereNotNull('confidence')->value('id');
            app(OutcomeEnrichment::class)->enrich((string) $id, 'discarded');
        },
        'ai.confidence', ['result' => ['discarded']], 0.0, 1.0,
    ],
    'a widget was only a trial: nothing of it counts any more' => [
        static fn (GoldenScene $scene) => app(WidgetDesigner::class)->update(Widget::query()->findOrFail($scene->week->widget), ['test_mode' => true], $scene->boss->identifier()),
        'livechat.chats_started', [], 2.0, 0.0,
    ],
    'somebody joins a department: yesterday they were not in it' => [
        static fn (GoldenScene $scene) => app(DepartmentAccess::class)->grant($scene->week->abeba, $scene->week->support, $scene->boss->identifier()),
        'agent.active_time', [], 3300.0, 3300.0,
    ],
    'a department gets opening hours of its own: last week it had the company’s' => [
        static fn (GoldenScene $scene) => app(CalendarWriter::class)->create('Short days', $scene->week->world->zone, array_fill_keys(['1', '2', '3', '4', '5'], [['open' => '12:00', 'close' => '13:00']]), $scene->boss->identifier(), departmentId: $scene->week->payments),
        'tickets.frt_bh.avg', [], 1500.0, 1500.0,
    ],
    'the hours of the company are switched off: last week they counted' => [
        static fn (GoldenScene $scene) => app(CalendarWriter::class)->update((string) DB::table('business_calendars')->where('is_tenant_default', true)->value('id'), ['active' => false], $scene->boss->identifier()),
        'tickets.frt_bh.avg', [], 1500.0, 1500.0,
    ],
]);

it('leaves the days alone on which there were no opening hours yet, when a company sets its first ones (EC-09, NFR-06)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $w = $scene->week->world;
        DB::connection('pgsql_platform')->table('business_calendars')->delete();
        $w->ticket($w->day(0, '17:00:00'), $w->chat($w->customer('Over night')))->reply($w->day(1, '09:00:00'), $scene->boss->identifier())->save();
        $scene->fillAndCount();
        expect(valueOf($scene, 'tickets.frt_bh.avg'))->toBe(57_600.0);

        app(CalendarWriter::class)->create('Office', $w->zone, array_fill_keys(['1', '2', '3', '4', '5'], [['open' => '08:00', 'close' => '18:00']]), $scene->boss->identifier(), isTenantDefault: true);
        hearOut($scene);

        expect(app(Sampler::class)->check(1000, 100_000)['drifted'])->toBe(0)->and(valueOf($scene, 'tickets.frt_bh.avg'))->toBe(57_600.0);
    }, counted: false, lived: false);
});
