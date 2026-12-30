<?php

declare(strict_types=1);

namespace App\Support\Problem;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One "not found" answer for every caller that reads JSON (Doc 01 T-07, C-04, C-10): fixed code, fixed text.
 *
 * The exception's own text is not used, and nothing is looked up: this class does not know why the thing was not
 * found, so it cannot say. A page that a person opens in the browser keeps the normal 404 page.
 */
final class NotFoundAnswer
{
    public static function for(NotFoundHttpException $exception, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*') && ! $request->expectsJson()) {
            return null;
        }

        return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, 'not found');
    }
}
