<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\I18n\TelemetricTranslator;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The sweep of Doc 16 T-08 asks for the made-up language with this header. Live and staging systems do not know it. */
final class SpeakTestLanguage
{
    public const HEADER = 'X-Test-Language';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $translator = app('translator');
        if (! $request->headers->has(self::HEADER) || ! app()->environment(['local', 'testing']) || ! $translator instanceof TelemetricTranslator) {
            return $next($request);
        }
        $translator->speakTestLanguage(true);
        try {
            return $next($request);
        } finally {
            $translator->speakTestLanguage(false); // the worker serves other people next
        }
    }
}
