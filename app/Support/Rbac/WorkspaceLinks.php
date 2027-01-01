<?php

declare(strict_types=1);

namespace App\Support\Rbac;

use App\Models\User;

/**
 * Doc 07 FR-03 (the profile menu) and FR-23 (⌘K: "Actions (navigate, …)"): the ways out of the inbox to
 * the other staff pages. Only pages this person may open are in the list — a link that answers 403 is a
 * promise the page does not keep (BR-03: absence, no lock icon).
 *
 * Each row names its pages in order; the first one the person may open is its link.
 */
final class WorkspaceLinks
{
    public const ROWS = [
        'customers' => ['customers.directory.page'],
        'kb' => ['kb.ui.manager'],
        'supervisor' => ['ai.backoffice.supervisor'],
        'workflow' => ['workflow.hub', 'workflow.sla', 'workflow.forms', 'workflow.fields'],
        'macros' => ['workflow.macros'],
        'organization' => ['org.screens.organization'],
        'staff' => ['staff.screens.index'],
        'roles' => ['rbac.screens.roles'],
        'telegram' => ['telegram.screens.bots', 'telegram.screens.connections'],
        'sms' => ['sms.screens.templates', 'sms.screens.gateways', 'sms.screens.optouts'],
        'widgets' => ['widgets.screens.index'],
        'tags' => ['tags.screens.manager'],
        'ai' => ['ai.backoffice.persona', 'ai.backoffice.thresholds', 'ai.backoffice.guardrails', 'ai.backoffice.providers', 'ai.backoffice.killswitches'],
    ];

    public function __construct(
        private readonly CapabilityMapProvider $maps,
        private readonly PagePermission $pages,
    ) {}

    /** @return list<array{key: string, href: string, label: string}> */
    public function for(User $user): array
    {
        $map = $this->maps->mapFor($user);
        $out = [];
        foreach (self::ROWS as $key => $names) {
            foreach ($names as $name) {
                if ($map->allows($this->pages->of($name))) {
                    $out[] = ['key' => $key, 'href' => route($name, absolute: false), 'label' => (string) __('inbox.links.'.$key)];

                    break;
                }
            }
        }

        return $out;
    }
}
