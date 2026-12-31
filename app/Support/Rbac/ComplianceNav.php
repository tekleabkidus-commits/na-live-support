<?php

declare(strict_types=1);

namespace App\Support\Rbac;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * The Backoffice menu's rows for the audit log and for privacy requests (Doc 17 section 8), sent
 * the way TelegramNav sends its row: finished links for whoever may open them, nothing else.
 */
final class ComplianceNav
{
    public function __construct(private readonly CapabilityMapProvider $maps) {}

    /** @return list<array{key: string, href: string, label: string}> */
    public function for(Request $request): array
    {
        $user = $request->is('admin', 'admin/*', 'conversations/*') ? $request->user('staff') : null;
        if (! $user instanceof User) {
            return [];
        }
        $map = $this->maps->mapFor($user);
        $rows = [];
        if ($map->allows('audit.view')) {
            $rows[] = ['key' => 'audit', 'href' => '/admin/audit/log', 'label' => (string) __('audit.nav.audit')];
        }
        if ($map->allows('customers.delete') || $map->allows('customers.export')) {
            $rows[] = ['key' => 'privacy', 'href' => $map->allows('customers.delete') ? '/admin/privacy/erasures' : '/admin/privacy/exports', 'label' => (string) __('audit.nav.privacy')];
        }

        return $rows;
    }
}
