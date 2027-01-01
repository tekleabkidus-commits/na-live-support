<?php

declare(strict_types=1);

namespace App\Http\Controllers\Audit;

use App\Domain\Audit\Reading\AccessCounter;
use App\Domain\Audit\Reading\ObjectTimeline;
use App\Domain\Audit\Reading\Reader;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The history inside other screens (Doc 17 FR-07). The door has no permission key of its own: who
 * may open the object may see its history, and ObjectTimeline asks exactly that.
 */
final class ObjectTimelineController
{
    public function __construct(private readonly ObjectTimeline $timeline, private readonly AccessCounter $counter) {}

    public function show(Request $request, string $id, string $type): JsonResponse
    {
        $cursor = $request->query('cursor');
        $reader = $this->reader($request, $id);
        $page = $this->timeline->page($reader, $type, $id, is_string($cursor) && $cursor !== '' ? $cursor : null);
        $this->seen($reader, $page['entries']);

        return $this->fresh($page);
    }

    public function trace(Request $request, string $id, string $entryId, string $type): JsonResponse
    {
        $reader = $this->reader($request, $id, $entryId);
        $trace = $this->timeline->trace($reader, $type, $id, $entryId);
        $this->seen($reader, $trace['entries']);

        return $this->fresh($trace);
    }

    public function settings(Request $request): JsonResponse
    {
        /** @var array{keys: list<string>} $input */
        $input = $request->validate(['keys' => ['required', 'array', 'max:100'], 'keys.*' => ['string', 'max:128']]);
        /** @var User $user */
        $user = $request->user();

        return $this->fresh(['settings' => (object) $this->timeline->settings(Reader::of($user), $input['keys'])]);
    }

    /** @param list<array<string, mixed>> $entries */
    private function seen(Reader $reader, array $entries): void
    {
        $this->counter->count($reader->user->identifier(), count(array_filter($entries, static fn (array $e): bool => ($e['high'] ?? false) === true)), null);
    }

    private function reader(Request $request, string ...$ids): Reader
    {
        foreach ($ids as $id) {
            if (! Str::isUuid($id)) {
                throw new ModelNotFoundException;
            }
        }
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
