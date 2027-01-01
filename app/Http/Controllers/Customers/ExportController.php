<?php

declare(strict_types=1);

namespace App\Http\Controllers\Customers;

use App\Domain\Privacy\Erasure\ErasureRequests;
use App\Domain\Privacy\SubjectExport\SubjectExports;
use App\Http\Controllers\Customers\Concerns\ResolvesCustomer;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The doors on the customer's own page (Doc 08 SEC-04): ask for the data package, fetch it, and
 * ask for an erasure. What follows is Doc 17's: SubjectExports builds and hands out the package
 * (never a part of one, FS-05), ErasureRequests needs a second person before anything goes.
 */
final class ExportController
{
    use ResolvesCustomer;

    public function __construct(private readonly SubjectExports $exports, private readonly ErasureRequests $erasures) {}

    public function request(Request $request, string $customerId): JsonResponse
    {
        $this->customer($customerId); // C-10

        return new JsonResponse(['export_id' => $this->exports->request($this->user($request), $customerId)], 202);
    }

    public function url(Request $request, string $customerId, string $exportId): JsonResponse
    {
        $this->customer($customerId);
        $url = $this->exports->download($this->user($request), $customerId, $exportId);

        // FS-05: not complete = not signable; absent and partial are the same honest answer.
        return $url === null ? ProblemDetails::response(ErrorCode::ResourceNotFound, 404, __('customers.export.not_ready')) : new JsonResponse(['url' => $url]);
    }

    public function initiateErasure(Request $request, string $customerId): JsonResponse
    {
        $this->customer($customerId); // C-10

        /** @var array{reason: string, source?: string, scope?: string, conversations?: list<string>} $input */
        $input = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'source' => ['in:customer_request,regulator,operator_policy'],
            'scope' => ['in:full,conversations'],
            'conversations' => ['required_if:scope,conversations', 'array', 'min:1', 'max:500'],
            'conversations.*' => ['uuid'],
        ]);
        $created = $this->erasures->create($this->user($request), $customerId, [
            'source' => $input['source'] ?? 'customer_request', 'scope' => $input['scope'] ?? 'full', 'notes' => $input['reason'], 'conversations' => $input['conversations'] ?? [],
        ]);

        return new JsonResponse(['initiated' => true] + $created, 202);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
