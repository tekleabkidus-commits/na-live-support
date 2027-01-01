<?php

declare(strict_types=1);

namespace App\Http\Controllers\Audit;

use App\Domain\Audit\Investigations\Investigations;
use App\Domain\Audit\Reading\Reader;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Doc 17 FR-09: saved investigations. */
final class InvestigationsController
{
    public function __construct(private readonly Investigations $investigations) {}

    public function store(Request $request): JsonResponse
    {
        /** @var array{name: string, filters?: array<string, mixed>, shared?: bool} $input */
        $input = $request->validate(['name' => ['required', 'string', 'min:2', 'max:120'], 'filters' => ['array'], 'shared' => ['boolean']]);

        return new JsonResponse(['id' => $this->investigations->save($this->reader($request), $input['name'], $input['filters'] ?? [], $input['shared'] ?? false)], 201);
    }

    public function rename(Request $request, string $id): JsonResponse
    {
        /** @var array{name: string} $input */
        $input = $request->validate(['name' => ['required', 'string', 'min:2', 'max:120']]);
        $this->investigations->change($this->reader($request), $id, $input['name'], null);

        return $this->list($request);
    }

    public function share(Request $request, string $id): JsonResponse
    {
        /** @var array{shared: bool} $input */
        $input = $request->validate(['shared' => ['required', 'boolean']]);
        $this->investigations->change($this->reader($request), $id, null, $input['shared']);

        return $this->list($request);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->investigations->delete($this->reader($request), $id);

        return $this->list($request);
    }

    private function list(Request $request): JsonResponse
    {
        return new JsonResponse(['items' => $this->investigations->list($this->reader($request))]);
    }

    private function reader(Request $request): Reader
    {
        /** @var User $user */
        $user = $request->user();

        return Reader::of($user);
    }
}
