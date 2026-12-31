<?php

declare(strict_types=1);

namespace App\Domain\Modules;

use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a door of a switched-off module answers (Doc 16 FR-12): never the page, never a
 * "not found" either, because the module is hidden and not gone (N-19).
 *
 *   an API call          403 `feature_disabled`, naming the module (Doc 01 T-07)
 *   a page in a browser  a calm page that says the same, with the way to the switch
 *   the chat's script    an empty script, so the operator's own site shows nothing at all
 */
final class ModuleOffAnswer
{
    /** The two documents a stranger's website loads: silence there, never an error text. */
    private const SILENT = ['widget.shim' => 'application/javascript; charset=utf-8', 'widget.panel' => 'text/html; charset=utf-8'];

    public function __construct(private readonly ModuleCatalog $catalog, private readonly ModuleGate $gate) {}

    /** The answer when this request belongs to a module that is off, or null to let it through. */
    public function for(Request $request): ?Response
    {
        $name = $request->route()?->getName();
        if (! is_string($name)) {
            return null;
        }
        foreach ($this->catalog->modulesOfRoute($name) as $module) {
            if (! $this->gate->on($module)) {
                return $this->answer($request, $name, $module);
            }
        }

        return null;
    }

    public function problem(string $module): JsonResponse
    {
        $label = $this->label($module);

        return ProblemDetails::response(
            code: ErrorCode::FeatureDisabled,
            status: 403,
            detail: (string) __('foundation.error.feature_disabled_detail', ['module' => $label]),
            extra: ['feature' => $module],
        );
    }

    private function answer(Request $request, string $route, string $module): Response
    {
        if (isset(self::SILENT[$route])) {
            return new HttpResponse('', 200, ['Content-Type' => self::SILENT[$route], 'Cache-Control' => 'no-store']);
        }
        $isPage = $request->isMethod('GET') && ! $request->is('api/*', '*/api/*') && ($request->hasHeader('X-Inertia') || $request->acceptsHtml() && ! $request->expectsJson());
        if (! $isPage) {
            return $this->problem($module);
        }

        $page = Inertia::render('Admin/Settings/ModuleOff', [
            'module' => $this->label($module),
            'copy' => __('flags.off_page'),
        ])->toResponse($request);
        $page->setStatusCode(403);

        return $page;
    }

    private function label(string $module): string
    {
        return (string) __($this->catalog->entry($module)['label_i18n_key'] ?? $module);
    }
}
