<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Reports\Exports\ExportMaker;
use App\Domain\Reports\Exports\ExportRow;
use App\Domain\Reports\Exports\ExportStore;
use App\Domain\Reports\Exports\ExportTarget;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Store\Filler;
use App\Domain\Reports\Store\Projector;
use App\Jobs\Notifications\SendNotice;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Closure;
use Database\Seeders\Support\ReportWorld;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Doc 15 FR-16, FR-17: a small company with one past week that can be counted by hand, for the tests of files and schedules.
 *
 * Payments: Hana ("ሃና ግርማ") answers 3 tickets after 60, 120 and 180 s; Deposits: somebody who calls themselves
 * "=HYPERLINK(…)" answers 1 after 600 s. So: 4 handled, median first reply 150 s.
 */
final class ExportScene
{
    public const RIGHTS = ['reports.view', 'reports.export', 'reports.schedule', 'reports.agents.individual', 'reports.dashboards.create', 'tickets.view', 'customers.rg_flag.view'];

    public const TRICK = '=HYPERLINK("http://evil.example","Sara")';

    public string $payments = '';

    public string $deposits = '';

    public string $paymentsQueue = '';

    public string $depositsQueue = '';

    public function __construct(public readonly Tenant $tenant, public readonly User $boss, public readonly User $hana, public readonly ReportWorld $world) {}

    /** @param Closure(self): void $test */
    /** The queue hands over the notices that wait (Doc 16 FR-09). */
    public static function handsOver(): void
    {
        foreach (DB::table('notification_deliveries')->where('state', 'waiting')->pluck('id') as $id) {
            app()->call([new SendNotice((string) $id), 'handle']);
        }
    }

    public static function run(Closure $test): void
    {
        $tenant = createTenant();
        activateTenant($tenant);
        bindTenant($tenant);
        Storage::fake('media');
        Queue::fake(); // the tests start the work themselves; a changed role would knock at a socket server that is not there
        config(['media.disk' => 'media']);
        $boss = self::person('Marta Gebre', self::RIGHTS);
        $hana = self::person('ሃና ግርማ', ['tickets.view']);
        $sara = self::person(self::TRICK, ['tickets.view']);
        $scene = new self($tenant, $boss, $hana, new ReportWorld($tenant->identifier()));
        commitFixtures();
        try {
            $w = $scene->world;
            [$scene->payments, $scene->paymentsQueue] = $w->department('Payments', 4);
            [$scene->deposits, $scene->depositsQueue] = $w->department('Deposits', 4);
            foreach ([[$scene->payments, $scene->paymentsQueue, $hana, 0, 60], [$scene->payments, $scene->paymentsQueue, $hana, 1, 120], [$scene->payments, $scene->paymentsQueue, $hana, 2, 180], [$scene->deposits, $scene->depositsQueue, $sara, 2, 600]] as $n => [$department, $queue, $agent, $day, $seconds]) {
                $chat = $w->chat($w->customer('Customer '.$n));
                $w->message($w->day($day, '09:00:00'), $chat, 'customer');
                $answer = (new \DateTimeImmutable($w->day($day, '09:00:00')))->modify("+{$seconds} seconds")->format('Y-m-d H:i:s');
                $w->ticket($w->day($day, '09:00:00'), $chat, ['department_id' => $department, 'subject' => $n === 3 ? '+1+1' : '[FIXTURE] ticket '.$n])
                    ->waits($w->day($day, '09:00:00'), $queue)->assigned($w->day($day, '09:00:10'), $agent->identifier())
                    ->reply($answer, $agent->identifier())->resolved($w->day($day, '10:00:00'), $agent->identifier())->save();
            }
            bindTenant($tenant);
            app(Filler::class)->fill();
            app(Projector::class)->drain();
            $test($scene);
        } finally {
            if (DB::connection('pgsql')->transactionLevel() > 0) {
                DB::connection('pgsql')->rollBack(0);
            }
            cleanupTenants([$tenant->identifier()]);
        }
    }

    /**
     * As if the clock had moved on: the schedule was due so long ago, at the hour it is made for. With another hour, the real one
     * could come by in the same minute and be due as well.
     */
    public static function fallsDue(string $schedule, string $ago = '1 minute'): string
    {
        $row = DB::selectOne("SELECT at::text AS at, to_char(at AT TIME ZONE 'Africa/Addis_Ababa', 'HH24:MI') AS time, extract(isodow FROM at AT TIME ZONE 'Africa/Addis_Ababa')::int AS weekday,
                    extract(day FROM at AT TIME ZONE 'Africa/Addis_Ababa')::int AS day FROM (SELECT date_trunc('minute', clock_timestamp()) - ?::interval AS at) t", [$ago]);
        assert($row !== null);
        DB::update("UPDATE report_schedules SET next_run_at = ?::timestamptz, run_time = ?, run_day = CASE cadence WHEN 'weekly' THEN ?::int WHEN 'monthly' THEN ?::int END WHERE id = ?", [$row->at, $row->time, $row->weekday, $row->day, $schedule]);

        return $row->at;
    }

    /** @param list<string> $rights */
    public static function person(string $name, array $rights, string $scope = 'All'): User
    {
        $user = User::factory()->create(['name' => $name]);
        self::give($user, $rights, $scope);

        return $user;
    }

    /** @param list<string> $rights */
    public static function give(User $user, array $rights, string $scope = 'All'): void
    {
        $role = Role::query()->create(['name' => 'Export '.Str::random(8), 'color' => 'role-agent', 'permissions' => $rights, 'scopes' => ['tickets' => $scope, 'conversations' => $scope, 'customers' => $scope, 'reports' => $scope]]);
        $user->forceFill(['role_id' => $role->getKey()])->save();
        app(CapabilityCacheInvalidator::class)->forgetUser($user);
    }

    /** @param array<string, mixed> $more */
    public function ask(array $more = []): ReportAsk
    {
        return ReportAsk::from($more + ['preset' => 'custom', 'from' => $this->world->day(0, ''), 'to' => $this->world->day(6, ''), 'compare' => 'none']);
    }

    /** @param array{kind: string, key: string, side?: string} $target */
    public function request(array $target, string $format, ?ReportAsk $ask = null, ?User $user = null, string $language = 'en'): string
    {
        $user ??= $this->boss;

        return app(ExportStore::class)->request($user, ExportTarget::from($target), $format, $ask ?? $this->ask(), ReportViewer::of($user), $language);
    }

    /** @param array{kind: string, key: string, side?: string} $target */
    public function make(array $target, string $format, ?ReportAsk $ask = null, ?User $user = null, string $language = 'en'): ExportRow
    {
        return $this->finish($this->request($target, $format, $ask, $user, $language));
    }

    public function finish(string $id): ExportRow
    {
        app(ExportMaker::class)->run($id);

        return app(ExportStore::class)->find($id) ?? throw new \RuntimeException('no export');
    }

    public function bytes(ExportRow $row): string
    {
        return (string) Storage::disk('media')->get((string) $row->path);
    }

    /** @return list<list<string>> */
    public function csv(ExportRow $row): array
    {
        $out = [];
        foreach (explode("\r\n", substr($this->bytes($row), 3)) as $line) {
            $out[] = array_map(strval(...), str_getcsv($line, ',', '"', ''));
        }

        return $out;
    }

    /**
     * The workbook as Excel would read it: sheet name → rows → column letters → value; "f" where a formula stands.
     *
     * @return array<string, array<int, array<string, array{t: string, v: string}>>>
     */
    public function xlsx(ExportRow $row): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'xlsx-test-');
        file_put_contents($file, $this->bytes($row));
        $zip = new ZipArchive;
        expect($zip->open($file, ZipArchive::CHECKCONS))->toBeTrue();
        $book = simplexml_load_string((string) $zip->getFromName('xl/workbook.xml'));
        $out = [];
        foreach ($book->sheets->sheet as $i => $sheet) {
            $xml = simplexml_load_string((string) $zip->getFromName('xl/worksheets/sheet'.$sheet['sheetId'].'.xml'));
            $rows = [];
            foreach ($xml->sheetData->row as $line) {
                foreach ($line->c as $cell) {
                    $rows[(int) $line['r']][preg_replace('/\d+/', '', (string) $cell['r'])] = ['t' => isset($cell->f) ? 'f' : ((string) $cell['t'] ?: 'n'), 'v' => isset($cell->is) ? (string) $cell->is->t : (string) $cell->v];
                }
            }
            $out[(string) $sheet['name']] = $rows;
        }
        $zip->close();
        unlink($file);

        return $out;
    }

    /** What stands in a PDF for a reader. */
    public function pdf(ExportRow $row): string
    {
        return PdfText::of($this->bytes($row));
    }

    /** @return list<string> the bell rows of a category, by user id */
    public static function bells(string $category): array
    {
        return array_values(DB::table('inbox_notifications')->where('category', $category)->orderBy('user_id')->pluck('user_id')->all());
    }

    /** @return list<array<string, mixed>> */
    public static function audits(string $action): array
    {
        return array_values(DB::table('audit_log')->where('action_key', $action)->orderBy('id')->pluck('payload')->map(static fn (string $json): array => (array) json_decode($json, true))->all());
    }
}
