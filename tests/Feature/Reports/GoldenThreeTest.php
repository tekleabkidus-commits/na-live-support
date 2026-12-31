<?php

declare(strict_types=1);

use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Store\Filler;
use App\Domain\Reports\Store\Projector;
use Database\Seeders\Support\ReportWorld;
use Illuminate\Support\Facades\DB;

test('smoke', function () {
    $tenant = createTenant();
    $boss = grantAllPermissions(App\Models\User::factory()->create());
    $w = new ReportWorld($tenant->identifier());
    commitFixtures();
    try {
        [$dep, $queue] = $w->department('Payments', 4);
        $chat = $w->chat($w->customer('One'));
        $w->message($w->day(0, '09:00:00'), $chat, 'customer');
        $t = $w->ticket($w->day(0, '09:00:05'), $chat, ['department_id' => $dep])
            ->waits($w->day(0, '09:00:05'), $queue)->assigned($w->day(0, '09:02:05'), $boss->identifier())
            ->reply($w->day(0, '09:05:05'), $boss->identifier())->resolved($w->day(0, '09:30:05'), $boss->identifier())->closed($w->day(1, '09:30:05'))->save();
        bindTenant($tenant);
        $n = app(Filler::class)->fill();
        app(Projector::class)->drain();
        $q = app(MetricQuery::class);
        $range = ReportRange::preset('custom', 'Africa/Addis_Ababa', $q->now(), $w->day(0, ''), $w->day(6, ''));
        $v = ReportViewer::of($boss);
        foreach (app(App\Domain\Reports\Registry\MetricRegistry::class)->all() as $m) {
            if ($m->live()) { continue; }
            $r = $q->total($m->key, $range, ReportFilters::none(), $v);
            $s = $q->series($m->key, $range, 'day', ReportFilters::none(), $v);
            $q->series($m->key, $range, 'week', ReportFilters::none(), $v);
            foreach ($m->dimensions as $d) { $q->breakdown($m->key, $range, [$d], ReportFilters::none(), $v); }
            if ($r->n) file_put_contents("/tmp/out.txt", implode("", [$m->key, ' ', json_encode($r->value), ' n=', $r->n, ' ', json_encode(array_map(fn ($x) => $x->value, $s)), "\n"]), FILE_APPEND);
        }
    } finally {
        DB::connection('pgsql_platform')->table('report_facts')->where('tenant_id', $tenant->identifier())->delete();
        cleanupTenants([$tenant->identifier()]);
    }
});
