<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Foundation\Tenancy\EmergencyReadOnly;
use App\Domain\Foundation\Tenancy\ReadOnlyDoors;
use App\Domain\Foundation\Tenancy\TenantState;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The full-width banner above a page (Doc 01 §8): how the company stands right now, when that
 * is something everybody on the page must know.
 *
 * FR-05: a suspended company has no staff page, so the one surface that is left is the
 * sign-in card, in the browser of somebody who was just signed out (EnforceTenantState put the
 * state into that fresh session). A stranger's sign-in page says nothing (Doc 02 SEC-01).
 *
 * FS-03: while the emergency read-only mode is on, every staff page says so.
 */
final class ShareStanding
{
    public function handle(Request $request, Closure $next): Response
    {
        Inertia::share('standing', function () use ($request): array {
            $state = $request->hasSession() && $request->user('staff') === null ? $request->session()->get(EnforceTenantState::CLOSED_STATE) : null;
            $closed = is_string($state) ? TenantState::tryFrom($state) : null;

            return [
                'closed' => $closed === null ? null : (string) __($closed->bannerI18nKey()),
                'read_only' => $this->readOnly($request),
                'read_only_text' => (string) __('foundation.read_only.banner'),
            ];
        });

        /** @var Response $response */
        $response = $next($request);

        // FS-03: an open page is told by the next answer it gets, without a reload.
        $readOnly = $request->attributes->get(ReadOnlyDoors::HEADER);
        if (is_bool($readOnly)) {
            $response->headers->set(ReadOnlyDoors::HEADER, $readOnly ? '1' : '0');
        }

        return $response;
    }

    private function readOnly(Request $request): bool
    {
        $known = $request->attributes->get(ReadOnlyDoors::HEADER); // EnforceTenantState has just read it
        $user = $request->user('staff');

        return is_bool($known) ? $known : $user instanceof User
            && app(EmergencyReadOnly::class)->isOnFor($user->tenantId());
    }
}
