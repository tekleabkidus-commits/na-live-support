<?php

declare(strict_types=1);

namespace App\Http\Controllers\Audit;

use App\Domain\Audit\Holds\HoldService;
use App\Domain\Audit\Reading\Reader;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Doc 17 FR-10: legal holds. Seeing them needs audit.view, making and releasing one audit.export.
 *
 * @phpstan-import-type Scope from HoldService
 */
final class HoldsController
{
    private const TIME = "to_char(%1\$s AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS %2\$s";

    public function __construct(private readonly HoldService $holds) {}

    public function index(Request $request): JsonResponse
    {
        /** @var array{state?: string, cursor?: string} $input */
        $input = $request->validate(['state' => ['in:active,released'], 'cursor' => ['uuid']]);
        /** @var list<object{id: string, scope: string, actor_id: string|null, object_type: string|null, object_id: string|null, starts_on: string|null, ends_on: string|null}> $rows */
        $rows = DB::table('audit_holds')->leftJoin('users', 'users.id', '=', 'audit_holds.actor_id')
            ->when(($input['state'] ?? 'active') === 'released', fn ($q) => $q->whereNotNull('released_at'), fn ($q) => $q->whereNull('released_at'))
            ->when(isset($input['cursor']), fn ($q) => $q->where('audit_holds.id', '<', $input['cursor'] ?? ''))
            ->orderByDesc('audit_holds.id')->limit(26)
            ->get(['audit_holds.id', 'scope', 'actor_id', 'users.name AS actor_label', 'object_type', 'object_id', 'object_label', DB::raw('starts_on::text AS starts_on'), DB::raw('ends_on::text AS ends_on'), 'reason', 'created_by_label', 'released_by_label', 'release_reason',
                DB::raw(sprintf(self::TIME, 'audit_holds.created_at', 'created_at')), DB::raw(sprintf(self::TIME, 'released_at', 'released_at'))])->all();
        $reader = Reader::of($this->user($request));
        $items = array_map(fn (object $hold): array => (array) $hold + ['covers' => $this->holds->preview($reader, [
            'scope' => $hold->scope, 'actor_id' => $hold->actor_id, 'object_type' => $hold->object_type, 'object_id' => $hold->object_id, 'starts_on' => $hold->starts_on, 'ends_on' => $hold->ends_on,
        ])], array_slice($rows, 0, 25));

        return new JsonResponse(['items' => $items, 'next' => count($rows) > 25 ? $rows[24]->id : null]);
    }

    public function preview(Request $request): JsonResponse
    {
        return new JsonResponse($this->holds->preview(Reader::of($this->user($request)), $this->scope($request), $request->boolean('exact')));
    }

    public function store(Request $request): JsonResponse
    {
        /** @var array{reason: string} $input */
        $input = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);

        return new JsonResponse(['id' => $this->holds->create($this->user($request), $this->scope($request), $input['reason'])], 201);
    }

    public function release(Request $request, string $id): JsonResponse
    {
        /** @var array{reason: string} $input */
        $input = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);
        $this->holds->release($this->user($request), $id, $input['reason']);

        return new JsonResponse(['released' => true]);
    }

    /** @return Scope */
    private function scope(Request $request): array
    {
        /** @var Scope $scope */
        $scope = $request->validate([
            'scope' => ['required', 'in:tenant,actor,object,range'],
            'actor_id' => ['nullable', 'required_if:scope,actor', 'uuid', 'exists:users,id'],
            'object_type' => ['nullable', 'required_if:scope,object', 'string', 'regex:/^[a-z_]+$/', 'max:64'],
            'object_id' => ['nullable', 'required_if:scope,object', 'uuid'],
            'starts_on' => ['nullable', 'required_if:scope,range', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'required_if:scope,range', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ]);

        return $scope;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
