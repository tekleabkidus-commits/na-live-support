<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Domain\Reports\Query\PanelReader;
use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Store\ReportHealth;
use App\Domain\Reports\Support\Cast;
use App\Http\Controllers\Controller;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Auth\Tokens\TokenScopeGate;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Quota\Quota;
use App\Support\Quota\QuotaCheckUnavailable;
use App\Support\Quota\QuotaMeter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * FR-18: GET /v1/reports/{key}. One number of the dictionary by its key, for a program with an API token. The same reader,
 * scope, exclusions and refusals as every screen — a consumer, never a way round them.
 *
 *   ?preset=last_30_days | from=2026-12-01&to=2026-12-31 · compare=previous|year · by=queue[,stage] · over_time=1 · filters[queue][]=…
 */
final class ReportApiController extends Controller
{
    public function show(Request $request, string $key, MetricRegistry $registry, PanelReader $panels, QuotaMeter $quota, TokenScopeGate $gate): JsonResponse
    {
        try {
            $quota->allow(Quota::ApiRequestsPerMinute); // Doc 01 NFR-06, SEC-05: before any work; 429 names the quota
        } catch (QuotaCheckUnavailable) {
            return ProblemDetails::response(ErrorCode::OperationRefused, 503, (string) __('reports.state.error'), extra: ['reason' => 'not_counted']);
        }
        $metric = $registry->find($key);
        if ($metric === null) {
            return $registry->has($key)
                ? ProblemDetails::response(ErrorCode::OperationRefused, 503, (string) __('reports.state.error'), extra: ['reason' => 'error']) // FS-05
                : ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('reports.not_found'));
        }
        if ($metric->live()) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __('reports.refused.live_tier'), extra: ['reason' => 'live_tier']);
        }
        /** @var array<string, mixed> $query */
        $query = $request->query();
        $by = array_values(array_filter(explode(',', Cast::str($query['by'] ?? null) ?? '')));
        $metrics = [$key, ...$metric->companions]; // the honest triad comes together here too (BR-05)
        try {
            $ask = ReportAsk::from(array_intersect_key($query, array_flip(['preset', 'from', 'to', 'compare', 'filters'])) + ['preset' => isset($query['from']) || isset($query['to']) ? 'custom' : 'last_30_days']);
            $spec = PanelSpec::read(match (true) {
                $by !== [] => ['type' => 'table', 'metrics' => $metrics, 'by' => $by],
                $request->boolean('over_time') => ['type' => 'line', 'metrics' => $metrics],
                default => ['type' => 'kpi_card', 'metrics' => $metrics],
            });
        } catch (InvalidArgumentException $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $e->getMessage());
        }
        /** @var User $user */
        $user = $request->user();
        $answer = $panels->read($spec, $ask->range, $ask->filters, $this->viewer($user, $gate), app()->getLocale(), $ask->compare);
        $state = Cast::str($answer['state'] ?? null) ?? 'error';
        if (! in_array($state, ['ok', 'empty'], true)) {
            [$code, $status] = match ($state) {
                'restricted', 'no_scope', 'company_only' => [ErrorCode::Forbidden, 403],
                'error' => [ErrorCode::OperationRefused, 503],
                default => [ErrorCode::ValidationFailed, 422],
            };

            return ProblemDetails::response($code, $status, (string) __('reports.state.'.$state), extra: ['reason' => $state] + (isset($answer['faults']) ? ['faults' => $answer['faults']] : []));
        }

        return response()->json(['key' => $key, 'ask' => $ask->toArray(), 'health' => app(ReportHealth::class)->now()['state']] + $answer);
    }

    /** The person behind the key, with no right that was not given to the key as well (Doc 02 T-05: abilities ∩ the owner's rights). */
    private function viewer(User $user, TokenScopeGate $gate): ReportViewer
    {
        $token = $user->currentAccessToken();
        $has = static fn (string $right): bool => $token instanceof PersonalAccessToken && $gate->allows($token, $user, $right);

        return ReportViewer::of($user)->atMost(people: $has('reports.agents.individual'), rg: $has('customers.rg_flag.view'));
    }
}
