<?php

declare(strict_types=1);

namespace App\Http\Controllers\Audit;

use App\Domain\Audit\Exports\AuditExports;
use App\Domain\Audit\Reading\Reader;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Doc 17 FR-17: exports of the audit log. Everything here needs audit.export. */
final class AuditExportsController
{
    public function __construct(private readonly AuditExports $exports) {}

    public function index(Request $request): JsonResponse
    {
        /** @var array{cursor?: string} $input */
        $input = $request->validate(['cursor' => ['uuid']]);

        return new JsonResponse($this->exports->list($this->reader($request), $input['cursor'] ?? null));
    }

    public function store(Request $request): JsonResponse
    {
        /** @var array{source: string, formats: list<string>, filters?: array<string, mixed>, investigation?: string, with_verification?: bool} $input */
        $input = $request->validate([
            'source' => ['required', 'in:filters,investigation,object,verification'],
            'formats' => ['required', 'array', 'min:1'], 'formats.*' => ['in:csv,pdf'],
            'filters' => ['array'], 'filters.object' => ['required_if:source,object'], 'filters.object_type' => ['required_if:source,object'],
            'investigation' => ['nullable', 'required_if:source,investigation', 'uuid'], 'with_verification' => ['boolean'],
        ]);

        // With rules for two of its fields, the validator hands back only those two. EntryFilters checks them all.
        /** @var array<string, mixed> $filters */
        $filters = (array) $request->input('filters', []);
        $input['filters'] = $filters;

        return new JsonResponse(['id' => $this->exports->request($this->reader($request), $input)], 202);
    }

    public function download(Request $request, string $id): JsonResponse
    {
        return new JsonResponse(['url' => $this->exports->download($this->reader($request), $id)]);
    }

    private function reader(Request $request): Reader
    {
        /** @var User $user */
        $user = $request->user();

        return Reader::of($user);
    }
}
