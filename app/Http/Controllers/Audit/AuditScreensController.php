<?php

declare(strict_types=1);

namespace App\Http\Controllers\Audit;

use App\Domain\Audit\Exports\AuditExportBuilder;
use App\Domain\Audit\Investigations\Investigations;
use App\Domain\Audit\Reading\EntryFilters;
use App\Domain\Audit\Reading\Reader;
use App\Domain\Audit\Reading\SealStates;
use App\Domain\Audit\Registry\AuditMatrix;
use App\Models\User;
use App\Support\Rbac\PageCapabilities;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The pages of Backoffice → Audit log (Doc 17 section 8). What stands in a table comes from the JSON doors. */
final class AuditScreensController
{
    public function __construct(private readonly PageCapabilities $can, private readonly SealStates $seals, private readonly TenantContext $context) {}

    public function log(Request $request, Investigations $investigations): Response
    {
        $reader = $this->reader($request);
        $opened = is_string($id = $request->query('investigation')) ? $investigations->open($reader, $id) : null;
        try {
            $filters = $opened['filters'] ?? EntryFilters::from($request->except(['investigation']));
        } catch (ValidationException) {
            $filters = []; // a mistyped or old link opens the page without filters
        }

        return $this->page($request, 'Admin/Audit/Log', [
            'filters' => (object) $filters,
            'investigation' => $opened === null ? null : ['id' => $opened['id'], 'name' => $opened['name']],
            'modules' => $this->modules($reader),
            'objectTypes' => (array) __('audit.object'),
        ]);
    }

    public function investigations(Request $request, Investigations $investigations): Response
    {
        return $this->page($request, 'Admin/Audit/Investigations', ['items' => $investigations->list($this->reader($request))]);
    }

    public function holds(Request $request): Response
    {
        return $this->page($request, 'Admin/Audit/Holds', ['objectTypes' => (array) __('audit.object')]);
    }

    public function exports(Request $request): Response
    {
        return $this->page($request, 'Admin/Audit/Exports', [
            'userId' => $this->reader($request)->user->identifier(), 'pdfEntries' => AuditExportBuilder::PDF_ENTRIES, 'prefill' => $request->only(['source', 'investigation']) + ['filters' => (object) $request->except(['source', 'investigation'])],
        ]);
    }

    public function integrity(Request $request): Response
    {
        return $this->page($request, 'Admin/Audit/Integrity', []);
    }

    /** @param array<string, mixed> $props */
    private function page(Request $request, string $component, array $props): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render($component, $props + [
            't' => (array) __('audit'),
            'can' => $this->can->for($user, $component),
            'breaks' => $this->seals->openBreaks(),
            'today' => CarbonImmutable::now('UTC')->toDateString(),
            'timezone' => DB::table('tenants')->where('id', $this->context->tenantId())->value('timezone_name'),
        ]);
    }

    /** @return list<array{key: string, label: string, actions: list<array{key: string, label: string}>}> */
    private function modules(Reader $reader): array
    {
        /** @var array<string, string> $phrases */
        $phrases = (array) __('audit_actions');
        $absent = $reader->absent();
        $modules = [];
        foreach (AuditMatrix::byModule() as $module => $keys) {
            $keys = array_values(array_diff($keys, $absent)); // the list must not tell of what is absent (BR-03)
            $modules[] = ['key' => $module, 'label' => (string) __('audit.module.'.$module), 'actions' => array_map(static fn (string $k): array => ['key' => $k, 'label' => $phrases[$k] ?? $k], $keys)];
        }

        return $modules;
    }

    private function reader(Request $request): Reader
    {
        /** @var User $user */
        $user = $request->user();

        return Reader::of($user);
    }
}
