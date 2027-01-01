<?php

declare(strict_types=1);

namespace App\Domain\Reports\Pages;

use App\Domain\Ai\DecisionLog\DecisionLogScope;
use App\Domain\Ai\Supervisor\AnomalyScan;
use App\Domain\Reports\Query\Names;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Sources\EventTime;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * FR-09: the digest of Doc 09 FR-17 and its anomaly alerts, each with the report and the range that shows the same thing.
 * The digest is the reader's own (it is written per recipient, in their scope); the alerts need the supervisor's key.
 */
final class ReportFeed
{
    public function __construct(private readonly CapabilityMapProvider $maps, private readonly DecisionLogScope $scope, private readonly ReportClock $clock, private readonly Names $names) {}

    /** @return array{digest: ?array{at_us: int, day: string, bullets: list<string>, source: string, left_out: bool}, anomalies: list<array{at_us: int, kind: string, intent: ?string, topic: ?string, delta_pct: ?int, current: float, baseline: float, report: string, query: array<string, mixed>}>} */
    public function for(User $user): array
    {
        if (! $this->maps->verdictFor($user, 'reports.supervisor.live')->allowed) {
            return ['digest' => null, 'anomalies' => []];
        }

        return ['digest' => $this->digest($user), 'anomalies' => $this->anomalies($user)];
    }

    /** @return array{at_us: int, day: string, bullets: list<string>, source: string, left_out: bool}|null */
    private function digest(User $user): ?array
    {
        /** @var object{payload: ?string, us: int|string}|null $row */
        $row = DB::selectOne('SELECT response_payload AS payload, '.EventTime::us('created_at')." AS us FROM ai_decisions
              WHERE surface = 'supervisor' AND action = 'daily_digest' AND response_payload->>'recipient_id' = ? AND created_at >= clock_timestamp() - interval '7 days' ORDER BY created_at DESC LIMIT 1", [$user->identifier()]);
        if ($row === null) {
            return null;
        }
        $payload = Cast::map($row->payload);
        if (array_key_exists('rg_fires', Cast::map($payload['facts'] ?? null)) && ! $this->scope->seesRgSums($user)) {
            return null; // written while this person had the key (Doc 08 BR-03), as on the supervisor page
        }

        return [
            'at_us' => (int) $row->us,
            'day' => $this->local((int) $row->us)->modify('-1 day')->format('Y-m-d'), // it speaks of the day before
            'bullets' => array_map(static fn (string $line): string => ltrim($line, '- '), Cast::strings($payload['bullets'] ?? [])),
            'source' => Cast::str($payload['source'] ?? null) ?? 'template',
            'left_out' => ($payload['left_out'] ?? false) === true,
        ];
    }

    /** @return list<array{at_us: int, kind: string, intent: ?string, topic: ?string, delta_pct: ?int, current: float, baseline: float, report: string, query: array<string, mixed>}> */
    private function anomalies(User $user): array
    {
        $seesRgSums = $this->scope->seesRgSums($user);
        $rows = DB::table('ai_decisions')->where('surface', 'supervisor')->where('action', 'anomaly_scan')
            ->whereRaw("created_at >= clock_timestamp() - interval '7 days'")
            ->whereRaw("jsonb_array_length(coalesce(response_payload->?, response_payload->'alerts', '[]'::jsonb)) > 0", [$seesRgSums ? 'alerts' : AnomalyScan::WITHOUT_RG])
            ->orderByDesc('created_at')->limit(10)->selectRaw('response_payload, (extract(epoch from created_at) * 1000000)::bigint AS us')->get()->all();
        $viewer = ReportViewer::of($user);
        $out = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $us = Cast::int($row['us'] ?? 0);
            $day = $this->local($us - 3_600_000_000)->format('Y-m-d'); // the scan looks at the hour before
            foreach (AnomalyScan::alertsFor(Cast::map($row['response_payload'] ?? null), $seesRgSums) as $alert) {
                $kind = Cast::str($alert['kind'] ?? null) ?? 'volume';
                $intent = $kind === 'intent' ? Cast::str($alert['intent'] ?? null) : null;
                $out[] = [
                    'at_us' => $us, 'kind' => $kind, 'intent' => $intent, 'topic' => $intent === null ? null : ($this->names->of('intent', [$intent], $viewer, app()->getLocale())[$intent]['label'] ?? $intent), 'delta_pct' => isset($alert['delta_pct']) ? Cast::int($alert['delta_pct']) : null,
                    'current' => Cast::float($alert['current'] ?? 0), 'baseline' => Cast::float($alert['baseline'] ?? 0),
                    'report' => $kind === 'intent' ? 'ai' : 'customer',
                    'query' => ['preset' => 'custom', 'from' => $day, 'to' => $day, 'compare' => 'previous'] + ($intent === null ? [] : ['filters' => ['intent' => [$intent]]]),
                ];
            }
        }

        return array_slice($out, 0, 10);
    }

    private function local(int $us): DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.intdiv($us, 1_000_000)))->setTimezone(new DateTimeZone($this->clock->timezone()));
    }
}
