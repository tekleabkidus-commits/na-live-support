<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Postgres can hold neither a null byte nor text that is not UTF-8. Doc 15 takes free text at many doors (filters, names,
 * searches, widgets); refused here once, it is a fault of the ask and never a broken page.
 */
final class RefuseUnreadableText
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $readable = true;
        $input = $request->all();
        array_walk_recursive($input, static function (mixed $value) use (&$readable): void {
            $readable = $readable && (! is_string($value) || (! str_contains($value, "\0") && mb_check_encoding($value, 'UTF-8')));
        });

        return $readable ? $next($request) : ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __('reports.unreadable'));
    }
}
