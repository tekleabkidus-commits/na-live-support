<?php

declare(strict_types=1);

namespace App\Http\Controllers\Privacy;

use App\Domain\Customers\Search\CustomerSearch;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Finds a customer for a request, through the one search that knows the viewer's scope. */
final class CustomerPicker
{
    public function __construct(private readonly CustomerSearch $search) {}

    public function answer(Request $request, User $viewer): JsonResponse
    {
        /** @var array{q: string} $input */
        $input = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        $hits = array_slice($this->search->search($input['q'], $viewer)['hits'], 0, 10);

        return new JsonResponse(['items' => array_map(static fn (array $hit): array => [
            'id' => $hit['id'], 'name' => $hit['display_name'], 'code' => 'C-'.strtoupper(substr($hit['id'], -8)), 'hint' => isset($hit['usernames'][0]) ? '@'.ltrim($hit['usernames'][0], '@') : ($hit['phones'][0] ?? null),
        ], $hits)]);
    }
}
