<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Input that a JSON door refuses is answered as a problem (C-04), for doors that stand outside
 * `api/`, where the framework would send the caller back with a redirect.
 */
final class ValidationAsProblem
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        $e = $response->exception ?? null;
        if (! $e instanceof ValidationException || ! $request->expectsJson()) {
            return $response;
        }
        /** @var array<string, list<string>> $errors */
        $errors = $e->errors();

        return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $e->getMessage(), errors: $errors);
    }
}
