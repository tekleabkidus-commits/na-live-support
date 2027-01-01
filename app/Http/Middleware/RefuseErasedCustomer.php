<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Customers\Access\ScopedCustomer;
use App\Domain\Privacy\Erasure\ErasureRequests;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Doc 17 FR-15, EC-10: once an erasure has been approved, nothing is written into that customer's
 * profile any more, by anybody. For a customer the caller cannot see, the answer stays the
 * neutral miss (C-10): the scope is asked first.
 */
final class RefuseErasedCustomer
{
    public function __construct(private readonly ScopedCustomer $customers) {}

    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->route('customerId');
        $state = is_string($id) ? ErasureRequests::stateOf($this->customers->current($id)->identifier()) : null;

        /** @var Response */
        return $state === null ? $next($request) : ProblemDetails::response(ErrorCode::CustomerErased, 409, (string) __('privacy.error.customer_'.$state), extra: ['reason' => $state]);
    }
}
