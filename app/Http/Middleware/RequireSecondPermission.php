<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A second key for a door that needs two (Doc 17 FR-06: exporting the audit log is for people who
 * may read it). The route table names ONE key per door, `permission:…`; this one is asked after it,
 * by the same rules and with the same answer.
 */
final class RequireSecondPermission
{
    public function __construct(private readonly RequirePermission $permission) {}

    public function handle(Request $request, Closure $next, string $permissionKey): Response
    {
        return $this->permission->handle($request, $next, $permissionKey);
    }
}
