<?php

declare(strict_types=1);

namespace App\Http\Controllers\Audit;

use App\Domain\Audit\Reading\AccessCounter;
use App\Domain\Audit\Reading\EntryFilters;
use App\Domain\Audit\Reading\EntryPresenter;
use App\Domain\Audit\Reading\EntryQuery;
use App\Domain\Audit\Reading\Reader;
use App\Domain\Audit\Reading\SealStates;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The questions of the audit viewer (Doc 17 FR-08, EC-08). Reads only: there is no door that
 * changes an entry (AC-02). Every answer is made for this person at this moment and is never
 * kept, not even by the browser.
 *
 * @phpstan-import-type Entry from EntryPresenter
 */
final class AuditLogController
{
    public function __construct(
        private readonly EntryQuery $query,
        private readonly EntryPresenter $presenter,
        private readonly AccessCounter $counter,
        private readonly SealStates $seals,
    ) {}

    public function entries(Request $request): JsonResponse
    {
        $reader = $this->reader($request);
        $cursor = $request->query('cursor');
        $page = $this->query->page($reader, EntryFilters::from($request->except(['cursor'])), is_string($cursor) && $cursor !== '' ? $cursor : null);
        $entries = $this->presenter->present($page['rows'], $reader);
        $this->seen($reader, $entries);
        $days = array_values(array_unique(array_map(static fn (array $e): string => substr($e['at'], 0, 10), $entries)));

        return $this->fresh(['entries' => $entries, 'next' => $page['next'], 'days' => $this->seals->of($days)]);
    }

    public function count(Request $request): JsonResponse
    {
        $count = $this->query->count($this->reader($request), EntryFilters::from($request->all()));

        return $this->fresh(['count' => $count, 'capped' => $count === EntryQuery::COUNT_CAP]);
    }

    public function trace(Request $request, string $traceId): JsonResponse
    {
        $reader = $this->reader($request);
        $trace = Str::isUuid($traceId) ? $this->query->trace($reader, $traceId) : ['rows' => [], 'hidden' => 0, 'more' => 0];
        if ($trace['rows'] === [] && $trace['hidden'] === 0) {
            throw new ModelNotFoundException;
        }
        $entries = $this->presenter->present($trace['rows'], $reader);
        $this->seen($reader, $entries);

        return $this->fresh(['entries' => $entries, 'hidden' => $trace['hidden'], 'more' => $trace['more']]);
    }

    /** People for the filter "who": staff and service accounts, by name. */
    public function people(Request $request): JsonResponse
    {
        /** @var array{q?: string|null, id?: string} $input */
        $input = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'id' => ['uuid']]);
        $search = $input['q'] ?? '';
        $rows = DB::table('users')->when(isset($input['id']), fn ($q) => $q->where('id', $input['id'] ?? ''))->when($search !== '', fn ($q) => $q->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->orderBy('name')->limit(20)->get(['id', 'name', DB::raw('service_account_at IS NOT NULL AS machine')])->all();

        return $this->fresh(['people' => $rows]);
    }

    /** @param list<Entry> $entries */
    private function seen(Reader $reader, array $entries): void
    {
        $high = array_filter($entries, static fn (array $e): bool => $e['high']);
        $days = array_map(static fn (array $e): string => substr($e['at'], 0, 10), $high);
        $this->counter->count($reader->user->identifier(), count($high), $days === [] ? null : min($days));
    }

    private function reader(Request $request): Reader
    {
        /** @var User $user */
        $user = $request->user();

        return Reader::of($user);
    }

    /** @param array<string, mixed> $data */
    private function fresh(array $data): JsonResponse
    {
        return new JsonResponse($data, headers: ['Cache-Control' => 'no-store, private']);
    }
}
