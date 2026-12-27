<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Rbac\LandingPage;
use App\Support\Tenancy\RunsWithinTenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `/` — never a page of its own: guests go to the login card, staff to their
 * first page. No `auth:staff` on the route: that middleware runs before
 * SecurityHeaders, so its redirect would leave without the T-07 headers.
 */
final class LandingController
{
    use RunsWithinTenant;

    public function __invoke(Request $request, LandingPage $landing, TenantContext $context): RedirectResponse
    {
        $user = $request->user('staff');
        if (! $user instanceof User) {
            return redirect('/login');
        }

        return redirect()->route($this->withinTenant(
            $user->tenantId(),
            fn (): string => $landing->for($user),
            $context,
        ));
    }
}
