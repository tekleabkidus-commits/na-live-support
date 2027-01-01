<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;

/** What the product calls the company: the name it gave itself, or the one its workspace was opened with (Doc 16 FR-09). */
final class CompanyName
{
    public function __construct(private readonly SettingsRepository $settings, private readonly TenantContext $context) {}

    public function now(): string
    {
        $given = trim(Scalar::text($this->settings->get('tenant.company_name')));

        return $given !== '' ? $given : Scalar::text(DB::table('tenants')->where('id', $this->context->tenantId())->value('name'));
    }
}
