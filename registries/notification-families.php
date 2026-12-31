<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Notification families (Doc 16 FR-09, B6-S12): the rows of the preferences page
|------------------------------------------------------------------------------
|
| A person decides about "an SLA target is about to be missed", not about each of the technical
| categories in registries/notifications.php. Every category names its family there. One that
| names none is a row of its own, so a module's new category is never without a switch.
|
|   key        the family; label in lang/{en,am}/notifications.php under `family.`
|   on         channels that are on before anybody decided: in_app | email | sms
|              (sms is never on by itself, Doc 07 BR-05)
|   needs      the permission without which nothing of this family can reach a person, or null
|   template   the email it is sent with: staff_notice | workspace_alert
|
*/

return [
    ['key' => 'assignment', 'on' => ['in_app'], 'needs' => null, 'template' => 'staff_notice'],
    ['key' => 'mention', 'on' => ['in_app'], 'needs' => null, 'template' => 'staff_notice'],
    ['key' => 'follower', 'on' => ['in_app'], 'needs' => null, 'template' => 'staff_notice'],
    ['key' => 'escalation', 'on' => ['in_app'], 'needs' => null, 'template' => 'staff_notice'],
    ['key' => 'sla', 'on' => ['in_app'], 'needs' => null, 'template' => 'staff_notice'],
    ['key' => 'window_closing', 'on' => ['in_app'], 'needs' => null, 'template' => 'staff_notice'],
    ['key' => 'reply_failed', 'on' => ['in_app'], 'needs' => null, 'template' => 'staff_notice'],
    ['key' => 'bulk', 'on' => ['in_app'], 'needs' => null, 'template' => 'staff_notice'],
    ['key' => 'broadcast', 'on' => ['in_app'], 'needs' => null, 'template' => 'staff_notice'],
    ['key' => 'automation', 'on' => ['in_app'], 'needs' => null, 'template' => 'staff_notice'],
    ['key' => 'knowledge', 'on' => ['in_app'], 'needs' => 'kb.articles.create', 'template' => 'staff_notice'],
    ['key' => 'report', 'on' => ['in_app', 'email'], 'needs' => 'reports.supervisor.live', 'template' => 'staff_notice'],
    ['key' => 'queues', 'on' => ['in_app'], 'needs' => 'reports.supervisor.live', 'template' => 'staff_notice'],
    ['key' => 'channel', 'on' => ['in_app', 'email'], 'needs' => 'telegram.bots.manage', 'template' => 'workspace_alert'],
    ['key' => 'gateway', 'on' => ['in_app', 'email'], 'needs' => 'sms.gateways.manage', 'template' => 'workspace_alert'],
    ['key' => 'ai', 'on' => ['in_app'], 'needs' => 'reports.supervisor.live', 'template' => 'workspace_alert'],
    ['key' => 'workspace', 'on' => ['in_app', 'email'], 'needs' => 'settings.edit', 'template' => 'workspace_alert'],
    ['key' => 'security', 'on' => ['in_app', 'email'], 'needs' => null, 'template' => 'workspace_alert'],
];
