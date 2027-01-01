<?php

declare(strict_types=1);

namespace App\Http\Controllers\Privacy;

use App\Domain\Customers\Access\ScopedCustomer;
use App\Domain\Privacy\SubjectExport\SubjectExports;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Doc 17 FR-14: the data packages of customers. */
final class SubjectExportsController
{
    public function __construct(private readonly SubjectExports $exports, private readonly ScopedCustomer $customers) {}

    public function index(Request $request): JsonResponse
    {
        /** @var array{cursor?: string} $input */
        $input = $request->validate(['cursor' => ['uuid']]);

        return new JsonResponse($this->exports->list($this->user($request), $input['cursor'] ?? null));
    }

    public function store(Request $request): JsonResponse
    {
        /** @var array{customer_id: string} $input */
        $input = $request->validate(['customer_id' => ['required', 'uuid']]);
        $customer = $this->customers->find($this->user($request), $input['customer_id']);

        return new JsonResponse(['id' => $this->exports->request($this->user($request), $customer->identifier())], 202);
    }

    public function people(Request $request, CustomerPicker $picker): JsonResponse
    {
        return $picker->answer($request, $this->user($request));
    }

    public function download(Request $request, string $id): JsonResponse
    {
        $url = $this->exports->download($this->user($request), null, $id);

        return $url === null ? ProblemDetails::response(ErrorCode::ResourceNotFound, 404, (string) __('customers.export.not_ready')) : (new JsonResponse(['url' => $url]))->header('Cache-Control', 'no-store');
    }

    public function files(Request $request, string $id): JsonResponse
    {
        /** @var array{from?: int|string} $input */
        $input = $request->validate(['from' => ['integer', 'min:0']]);

        return (new JsonResponse($this->exports->files($this->user($request), $id, (int) ($input['from'] ?? 0))))->header('Cache-Control', 'no-store');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
