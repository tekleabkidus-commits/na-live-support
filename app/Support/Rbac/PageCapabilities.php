<?php

declare(strict_types=1);

namespace App\Support\Rbac;

use App\Models\User;

/**
 * T-04: the UI capability payload is MINIMAL — each Inertia page receives
 * only the keys it actually uses, computed from this manifest, never the
 * full matrix. Adding a capability to a page means adding it HERE, which is
 * what keeps the payload auditable (the test pins payload ⊆ manifest).
 */
final class PageCapabilities
{
    /** @var array<string, list<string>> page component → the keys it renders against */
    public const MANIFEST = [
        'Admin/Rbac/RolesList' => [
            'admin.roles.view', 'admin.roles.manage', 'admin.users.manage',
        ],
        'Admin/Rbac/RoleEditor' => [
            'admin.roles.view', 'admin.roles.manage',
        ],
        'Admin/Rbac/UserOverrides' => [
            'admin.users.view', 'admin.overrides.manage',
        ],
        'Admin/Rbac/PendingGrants' => [
            'admin.roles.view', 'admin.roles.manage', 'admin.overrides.manage',
        ],
        // ADR 0022: the Staff screen — disabling a person (Doc 03 §4.1) and clearing their
        // two-step sign-in (Doc 02 FR-08) each have their own key.
        'Admin/Staff/Staff' => [
            'admin.users.manage', 'admin.users.disable', 'admin.2fa.reset',
        ],
        // Doc 05 FR-01…FR-10: the bot registry and the confirm gate, and the tabs between them.
        'Admin/Telegram/Bots' => ['telegram.bots.view', 'telegram.bots.manage', 'telegram.connections.manage'],
        'Admin/Telegram/Connections' => ['telegram.bots.view', 'telegram.connections.manage'],
        // Doc 05 FR-21/FR-22: the window is a setting (Doc 16's own key). FR-30: the tools of the health page write.
        'Admin/Telegram/WindowSettings' => ['settings.edit', 'telegram.bots.manage'],
        'Admin/Telegram/Health' => ['telegram.bots.manage'],
        // Doc 04 FS-05 (R-17 class-2 fill): the re-drive button renders only
        // for holders of the key that gates the re-drive route (A-6).
        // Doc 11 §8 (S11 step 12): Backoffice → Organization — the keys its controls render against.
        'Admin/Org/Organization' => [
            'org.departments.manage', 'org.teams.manage', 'org.queues.manage', 'org.queues.pull_in',
        ],
        // Doc 11 FR-18 (S11 step 13): the delete wizards — both manage keys can reach a wizard page.
        'Admin/Org/RestructureWizard' => [
            'org.departments.manage', 'org.queues.manage',
        ],
        // Doc 12 §8 (S12 step 14): Backoffice → Workflow — each page's controls render against these keys.
        'Workflow/Hub' => ['automation.rules.view', 'sla.policies.view', 'forms.view', 'fields.manage', 'macros.personal.manage', 'settings.view'],
        'Workflow/Rules' => ['automation.rules.view', 'automation.rules.edit', 'automation.rules.activate'],
        'Workflow/RuleEditor' => ['automation.rules.view', 'automation.rules.edit', 'automation.rules.activate'],
        'Workflow/Webhooks' => ['automation.rules.view', 'settings.edit'],
        'Workflow/Sla' => ['sla.policies.view', 'sla.policies.edit'],
        'Workflow/Hours' => ['sla.policies.view', 'sla.policies.edit'],
        'Workflow/Macros' => ['macros.personal.manage', 'macros.shared.manage'],
        'Workflow/Fields' => ['fields.manage'],
        'Workflow/Forms' => ['forms.view', 'forms.edit', 'forms.publish'],
        'Workflow/FormBuilder' => ['forms.view', 'forms.edit', 'forms.publish'],
        'Workflow/Csat' => ['settings.view', 'settings.edit'],
        // Doc 13 §4.4 (S13 step 11): the Widget Designer — reads under view, every editor control under configure.
        'Admin/Widgets/Index' => ['webchat.widgets.view', 'webchat.widgets.configure'],
        'Admin/Widgets/Editor' => ['webchat.widgets.view', 'webchat.widgets.configure'],
        // Doc 14 (S14 step 13): the SMS pages — each page's buttons gate on the STOP-A keys it carries.
        'Admin/Sms/Templates' => ['sms.templates.view', 'sms.templates.create', 'sms.templates.edit', 'sms.templates.delete'],
        'Admin/Sms/Gateways' => ['sms.gateways.view', 'sms.gateways.manage', 'reports.view', 'settings.edit'],
        'Admin/Sms/Queue' => ['sms.send'],
        'Admin/Sms/OptOuts' => ['sms.optout.manage', 'customers.export'],
        'Admin/Sms/Broadcasts' => ['sms.send', 'sms.templates.view', 'sms.gateways.manage'],
        'Admin/Sms/Settings' => ['settings.view', 'settings.edit'],
        // Doc 15: the report area. `reports.view` opens it; these switch single controls on.
        'Reports/Home' => ['reports.dashboards.create', 'reports.export', 'reports.schedule', 'reports.supervisor.live'],
        'Reports/Family' => ['reports.dashboards.create', 'reports.export', 'reports.schedule', 'reports.supervisor.live', 'reports.agents.individual', 'ai.providers.manage', 'sms.gateways.view'],
        'Reports/Dashboards' => ['reports.dashboards.create', 'reports.dashboards.share', 'reports.supervisor.live'],
        'Reports/Dashboard' => ['reports.dashboards.create', 'reports.dashboards.share', 'reports.export', 'reports.agents.individual', 'reports.supervisor.live'],
        'Reports/Live' => ['reports.agents.individual', 'supervision.monitor', 'supervision.reassign', 'supervision.agent_status.force', 'supervision.broadcast', 'org.queues.pull_in', 'org.queues.manage', 'tickets.view', 'tickets.note', 'tickets.assign', 'reports.dashboards.create'],
        'Reports/Exports' => ['reports.export', 'reports.schedule'],
        'Reports/Schedules' => ['reports.export', 'reports.dashboards.create'],
        // Doc 16 §8: the settings Backoffice. Reading is `settings.view`; every control asks for its own key.
        'Admin/Settings/Group' => ['settings.view', 'settings.edit', 'admin.roles.manage'],
        'Admin/Settings/Languages' => ['settings.view', 'settings.edit', 'languages.manage'],
        'Admin/Settings/Texts' => ['settings.view', 'languages.manage'],
        'Admin/Settings/Branding' => ['settings.view', 'branding.edit'],
        'Admin/Settings/Notifications' => ['settings.view'],
        'Admin/Settings/NotificationRoles' => ['settings.view', 'settings.edit'],
        'Admin/Settings/Transfer' => ['settings.view', 'settings.edit', 'branding.edit'],
        'Admin/Settings/Flags' => ['settings.view', 'features.toggle', 'admin.roles.view'],
        'Admin/Settings/Stops' => ['features.toggle', 'ai.killswitch', 'settings.edit'],
        // Doc 17: the audit log's pages.
        'Admin/Audit/Log' => ['audit.export'],
        'Admin/Audit/Investigations' => ['audit.export'],
        'Admin/Audit/Holds' => ['audit.export'],
        'Admin/Audit/Exports' => ['audit.export'],
        'Admin/Audit/Integrity' => ['audit.export'],
        // Doc 17: a customer's data, taken out or erased.
        'Admin/Privacy/Erasures' => ['customers.delete', 'customers.export', 'audit.view'],
        'Admin/Privacy/Erasure' => ['customers.delete', 'customers.export', 'audit.view'],
        'Admin/Privacy/Exports' => ['customers.delete', 'customers.export'],
        'Conversations/DeadLetters' => [
            'tickets.reply',
        ],
    ];

    public function __construct(private readonly CapabilityMapProvider $maps) {}

    /**
     * @return array<string, bool> only the manifest's keys for this page
     */
    public function for(User $user, string $page): array
    {
        $map = $this->maps->mapFor($user);

        $can = [];
        foreach (self::MANIFEST[$page] ?? [] as $key) {
            $can[$key] = $map->allows($key);
        }

        return $can;
    }
}
