<?php

declare(strict_types=1);

namespace App\Http\Controllers\Privacy;

use App\Domain\Customers\Access\ScopedCustomer;
use App\Domain\Privacy\Erasure\ErasureRequests;
use App\Domain\Privacy\SubjectExport\PackageBuilder;
use App\Models\User;
use App\Support\Rbac\PageCapabilities;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** The pages of Backoffice → Privacy (Doc 17 section 8). */
final class PrivacyScreensController
{
    public function __construct(private readonly PageCapabilities $can, private readonly TenantContext $context, private readonly ScopedCustomer $customers) {}

    public function erasures(Request $request): Response
    {
        $customer = $request->query('customer');

        return $this->page($request, 'Admin/Privacy/Erasures', ['customer' => is_string($customer) ? $customer : null]);
    }

    public function erasure(Request $request, string $id, ErasureRequests $requests): Response
    {
        $row = $requests->find($id);
        if (! $this->customers->visible($this->user($request), $row->customer_id)) {
            throw new ModelNotFoundException;
        }

        return $this->page($request, 'Admin/Privacy/Erasure', ['id' => $row->id, 'reference' => $row->reference]);
    }

    public function exports(Request $request): Response
    {
        return $this->page($request, 'Admin/Privacy/Exports', ['pdfRows' => PackageBuilder::PDF_ROWS, 'days' => intdiv(config()->integer('audit.exports.expire_hours'), 24)]);
    }

    /** @param array<string, mixed> $props */
    private function page(Request $request, string $component, array $props): Response
    {
        $user = $this->user($request);
        /** @var object{timezone_name: string, default_language_code: string}|null $tenant */
        $tenant = DB::table('tenants')->where('id', $this->context->tenantId())->first(['timezone_name', 'default_language_code']);

        return Inertia::render($component, $props + [
            't' => ['shell' => array_merge((array) __('audit.shell'), (array) __('privacy.shell')), 'common' => array_merge((array) __('audit.common'), (array) __('privacy.common'))] + (array) __('privacy'),
            'can' => $this->can->for($user, $component),
            'actions' => (array) __('audit_actions'),
            'timezone' => $tenant->timezone_name ?? 'UTC',
            'language' => $tenant->default_language_code ?? 'en',
        ]);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
