<?php

declare(strict_types=1);

namespace App\Domain\Branding;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Whose look a page has while nobody is signed in (Doc 16 FR-01, B7-S13): the company of the link
 * that was opened, else the one this browser last signed in to, else the only one there is. The
 * page says no more than its logo: the same for an address with an account and one without (Doc 02
 * SEC-01), because it is never chosen by what somebody typed.
 */
final class GuestBrand
{
    /** Encrypted like every cookie, so a browser cannot name a company here. */
    public const COOKIE = 'na_brand';

    public const DAYS = 400;

    public function tenant(Request $request): ?string
    {
        $named = $request->attributes->get(self::COOKIE);
        if (is_string($named)) {
            return $named;
        }
        $cookie = $request->cookie(self::COOKIE);
        if (is_string($cookie) && Str::isUuid($cookie)) {
            return $cookie;
        }
        try {
            $only = DB::scalar('SELECT sole_active_tenant()');
        } catch (Throwable) {
            return null; // the sign-in page is drawn without a look before it is not drawn
        }

        return is_string($only) ? $only : null;
    }

    /** The page's own link said whose it is (an invitation, a new password). */
    public static function name(Request $request, string $tenantId): void
    {
        $request->attributes->set(self::COOKIE, $tenantId);
    }
}
