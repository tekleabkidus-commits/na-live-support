<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Notification-category registry (CLAUDE.md §2, Doc 14)
|------------------------------------------------------------------------------
|
| Every notification the platform can send belongs to a category registered
| here, with its 3-layer opt model. Doc 14 fills this in.
|
| Entry schema (all fields required):
|   category_key    string  dot-namespaced, e.g. "notify.ticket.assigned"
|   label_i18n_key  string  i18n key for the human label
|   default_channels list<string>  non-empty subset of: "in_app" | "email" | "sms" | "telegram"
|   layer_model     string  the 3-layer opt model: "platform" | "tenant" | "user"
|                           (which layer may switch this category off)
|   owning_doc      string  "DocNN"
|   family          string  the row of the preferences page (registries/notification-families.php);
|                           without one the category is a row of its own
|
*/

return [
    // ── Doc 08 (Customers) — registered at S08 step 1a, before their producers
    //    (the S23 C3 discipline: no producer ships uncategorised).
    [
        // NFR-02: merge is async UX — the completion notification is the
        // contract's other half (progress rides user.{id} realtime; completion
        // is durable and opt-modelled here).
        'category_key' => 'notify.customers.merge_completed',
        'family' => 'bulk',
        'label_i18n_key' => 'customers.notify.merge_completed',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc08',
    ],
    [
        // SEC-04: the export archive builds in the background; the signed-URL
        // ready signal arrives here ("you'll get a link when it is ready").
        'category_key' => 'notify.customers.export_ready',
        'family' => 'bulk',
        'label_i18n_key' => 'customers.notify.export_ready',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc08',
    ],

    // ── Doc 05 (Telegram) — the registry's first entries, per S23 correction
    //    C3: every admin notification Doc 05 mints is a registered category,
    //    same-commit as its producer (producers land steps 4–11; categories
    //    registered at step 1 so no producer can ship uncategorised).
    [
        // FR-09/US-04: connection paused or revoked — the operational alert.
        'category_key' => 'notify.telegram.connection_state',
        'family' => 'channel',
        'label_i18n_key' => 'telegram.notify.connection_state',
        'default_channels' => ['in_app', 'email'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc05',
    ],
    [
        // FR-05 direct mode: business updates arriving on a direct-mode bot —
        // the misconfiguration signal.
        'category_key' => 'notify.telegram.misconfigured_source',
        'family' => 'channel',
        'label_i18n_key' => 'telegram.notify.misconfigured_source',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc05',
    ],
    [
        // SEC-04: a connection pending unconfirmed for 10 minutes — a
        // security control's alert, not a courtesy.
        'category_key' => 'notify.telegram.connection_pending',
        'family' => 'channel',
        'label_i18n_key' => 'telegram.notify.connection_pending',
        'default_channels' => ['in_app', 'email'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc05',
    ],
    [
        // FS-04: flap damping — >3 transitions/hour collapse into one digest.
        'category_key' => 'notify.telegram.connection_flap_digest',
        'family' => 'channel',
        'label_i18n_key' => 'telegram.notify.connection_flap_digest',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc05',
    ],
    [
        // FR-22: the optional closing-window agent notification (gated by
        // telegram.window.closing_notify).
        'category_key' => 'notify.telegram.window_closing',
        'family' => 'window_closing',
        'label_i18n_key' => 'telegram.notify.window_closing',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc05',
    ],
    [
        // FS-02: the silently-broken-webhook alert (pending growth + no
        // inbound past threshold on a normally-active bot) — producer is
        // TelegramHealthPoll (S23 step 11, C3 same-commit).
        'category_key' => 'notify.telegram.webhook_silent',
        'family' => 'channel',
        'label_i18n_key' => 'telegram.notify.webhook_silent',
        'default_channels' => ['in_app', 'email'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc05',
    ],

    // ── Doc 07 (Unified Inbox) — FR-26's enumerated bell set, registered at
    //    S07 step 1 BEFORE any producer ships (the C3 precedent). All
    //    layer_model `user` and in_app-only by default: BR-05 — sounds and
    //    desktop notifications are per-user choices; the platform never
    //    force-enables noise. Per-category preference SURFACES are Doc 16's;
    //    the bell's quick mute is Doc 07's.
    [
        // FR-26: a ticket was assigned to me.
        'category_key' => 'notify.inbox.assignment',
        'family' => 'assignment',
        'label_i18n_key' => 'inbox.notify.assignment',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc07',
    ],
    [
        // FR-26: I was @mentioned in an internal note (Doc 04 note.mentioned).
        'category_key' => 'notify.inbox.mention',
        'family' => 'mention',
        'label_i18n_key' => 'inbox.notify.mention',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc07',
    ],
    [
        // FR-26: activity on a ticket I follow (Doc 06 FR-18's follower events).
        'category_key' => 'notify.inbox.follower',
        'family' => 'follower',
        'label_i18n_key' => 'inbox.notify.follower',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc07',
    ],
    [
        // FR-26: a ticket was escalated to me.
        'category_key' => 'notify.inbox.escalation',
        'family' => 'escalation',
        'label_i18n_key' => 'inbox.notify.escalation',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc07',
    ],
    [
        // FR-26: SLA warning on one of my tickets. The PRODUCER is Doc 12's
        // (warned/breached evaluation); the category closes the bell's type
        // set now, so the row type renders against fixtures until then.
        'category_key' => 'notify.inbox.sla_warning',
        'family' => 'sla',
        'label_i18n_key' => 'inbox.notify.sla_warning',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc07',
    ],
    [
        // FR-26: reply window closing on one of my tickets (consumes
        // telegram.window.closing; Doc 05 FR-22's notification option —
        // OPT-IN, hence in_app default with the user layer).
        'category_key' => 'notify.inbox.window_closing',
        'family' => 'window_closing',
        'label_i18n_key' => 'inbox.notify.window_closing',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc07',
    ],
    [
        // FR-26: a bulk operation I requested completed (ticket.bulk_completed).
        'category_key' => 'notify.inbox.bulk_completed',
        'family' => 'bulk',
        'label_i18n_key' => 'inbox.notify.bulk_completed',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc07',
    ],
    [
        // FR-26 as extended by the ruling of 2026-12-29: a reply I wrote did not go out (message.failed).
        'category_key' => 'notify.inbox.reply_failed',
        'family' => 'reply_failed',
        'label_i18n_key' => 'inbox.notify.reply_failed',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc07',
    ],
    [
        // Doc 09 FR-18/SEC-05: kill-switch state changes are HIGH-VISIBILITY —
        // every admin sees the banner and the notification (the in-app
        // mirror of the audit entry).
        'category_key' => 'notify.ai.killswitch_changed',
        'family' => 'ai',
        'label_i18n_key' => 'ai.notify.killswitch_changed',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc09',
    ],
    [
        // Doc 09 NFR-06/EC-12: the 80% daily-token alert (Doc 01's
        // quota.warning_80 metric surfaced as a notification to admins).
        'category_key' => 'notify.ai.quota_80',
        'family' => 'ai',
        'label_i18n_key' => 'ai.notify.quota_80',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc09',
    ],
    [
        // Doc 09 FR-17 (S09 step 11): anomaly alerts ("withdrawal complaints
        // +240% since 14:00") + sentiment-watch feed items to supervisors.
        'category_key' => 'notify.ai.anomaly',
        'family' => 'ai',
        'label_i18n_key' => 'ai.notify.anomaly',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc09',
    ],
    [
        // Doc 09 FR-17 (S09 step 11): the daily digest's delivery (per
        // manager, localized).
        'category_key' => 'notify.ai.digest',
        'family' => 'report',
        'label_i18n_key' => 'ai.notify.digest',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc09',
    ],
    [
        // Doc 10 FR-07: a variant was submitted for review (reviewers) (S10 step 4; registered BEFORE its producer ships — the S23 C3 discipline; bell delivery = a Doc 07 projector packet at the checkpoint).
        'category_key' => 'notify.kb.review_requested',
        'family' => 'knowledge',
        'label_i18n_key' => 'kb.notify.review_requested',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc10',
    ],
    [
        // Doc 10 FR-07: a reviewer requested changes (the author) (S10 step 4; registered BEFORE its producer ships — the S23 C3 discipline; bell delivery = a Doc 07 projector packet at the checkpoint).
        'category_key' => 'notify.kb.changes_requested',
        'family' => 'knowledge',
        'label_i18n_key' => 'kb.notify.changes_requested',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc10',
    ],
    [
        // Doc 10 FR-05/T-07: your editing lock was taken over (the displaced holder) (S10 step 4; registered BEFORE its producer ships — the S23 C3 discipline; bell delivery = a Doc 07 projector packet at the checkpoint).
        'category_key' => 'notify.kb.lock_taken_over',
        'family' => 'knowledge',
        'label_i18n_key' => 'kb.notify.lock_taken_over',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc10',
    ],
    [
        // Doc 11 FR-15: a supervisor's broadcast note to queue members (S11; registered BEFORE its producer ships — the S23 C3 discipline; DELIVERY is Doc 16's [D16]).
        'category_key' => 'notify.routing.broadcast',
        'family' => 'broadcast',
        'label_i18n_key' => 'routing.notify.broadcast',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc11',
    ],
    [
        // Doc 11 FR-11 / EC-04: a wait-fallback skill queue has held past routing.skill.no_match_alert_minutes (supervisors) (S11; delivery [D16]).
        'category_key' => 'notify.routing.no_skill_match',
        'family' => 'queues',
        'label_i18n_key' => 'routing.notify.no_skill_match',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc11',
    ],
    [
        // Doc 11 FR-16: a ticket entered the Rescue view (heartbeat loss / unreachable / orphan) (S11; delivery [D16]).
        'category_key' => 'notify.routing.rescue_flagged',
        'family' => 'queues',
        'label_i18n_key' => 'routing.notify.rescue_flagged',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc11',
    ],
    [
        // Doc 11 BR-07: the same pull-in recurred routing.pull_in.recurrence_hint times in a week — the "make permanent?" nudge, in-app only, never an auto-conversion (S11).
        'category_key' => 'notify.routing.pull_in_recurring',
        'family' => 'queues',
        'label_i18n_key' => 'routing.notify.pull_in_recurring',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc11',
    ],
    [
        // Doc 12 FR-03 notify (S12 step 13; EVENT-FAMILY AMENDMENT 2): the category a rule's notify action names by default — delivery is Doc 16's ([D16]).
        'category_key' => 'notify.automation.rule',
        'family' => 'automation',
        'label_i18n_key' => 'workflow.notify.rule',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc12',
    ],
    [
        // Doc 14 FR-19: the monthly SMS spend crossed the tenant's threshold (sms.cost.threshold) — Doc 16 delivers.
        'category_key' => 'notify.sms.cost_threshold',
        'family' => 'gateway',
        'label_i18n_key' => 'sms.notify.cost_threshold',
        'default_channels' => ['in_app', 'email'],
        'layer_model' => 'tenant',
        'owning_doc' => 'Doc14',
    ],
    [
        // Doc 14 FR-09 / FS-01 / FS-03: a gateway's health changed (circuit trip, missing-DLR rate) — "the alert names the gateway and error class".
        'category_key' => 'notify.sms.gateway_health',
        'family' => 'gateway',
        'label_i18n_key' => 'sms.notify.gateway_health',
        'default_channels' => ['in_app', 'email'],
        'layer_model' => 'tenant',
        'owning_doc' => 'Doc14',
    ],
    [
        // Doc 14 FR-01 security_notification: the STAFF category Doc 02's account events ride; the `sms` channel is
        // legal here but its staff phone + opt-in column are Doc 16's ([D16]) — until then in_app only.
        'category_key' => 'notify.security.staff_sms',
        'family' => 'security',
        'label_i18n_key' => 'sms.notify.staff_security',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc14',
    ],
    // ── Doc 16: what no other document had a category for.
    [
        // Doc 06 FR-08: a ticket of mine came back.
        'category_key' => 'notify.inbox.reopened',
        'family' => 'assignment',
        'label_i18n_key' => 'notifications.category.inbox_reopened',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc16',
    ],
    [
        // Doc 11 FR-15: a supervisor added me to a queue for a while.
        'category_key' => 'notify.inbox.pulled_in',
        'family' => 'assignment',
        'label_i18n_key' => 'notifications.category.inbox_pulled_in',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc16',
    ],
    [
        // Doc 14 FR-17: the SMS broadcast I started is finished or was stopped.
        'category_key' => 'notify.sms.broadcast_finished',
        'family' => 'bulk',
        'label_i18n_key' => 'notifications.category.sms_broadcast_finished',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc16',
    ],
    [
        // Doc 12 FR-04, EC-13: an automatic rule was stopped by its guard, or a webhook was switched off.
        'category_key' => 'notify.automation.problem',
        'family' => 'workspace',
        'label_i18n_key' => 'notifications.category.automation_problem',
        'default_channels' => ['in_app', 'email'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc16',
    ],
    [
        // Doc 01 NFR-06: a quota is used to 80 percent, or used up.
        'category_key' => 'notify.workspace.quota',
        'family' => 'workspace',
        'label_i18n_key' => 'notifications.category.workspace_quota',
        'default_channels' => ['in_app', 'email'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc16',
    ],
    [
        // Doc 16 EC-11: the records of a sender address are gone; mail goes out from the platform's own.
        'category_key' => 'notify.workspace.sender',
        'family' => 'workspace',
        'label_i18n_key' => 'notifications.category.workspace_sender',
        'default_channels' => ['in_app', 'email'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc16',
    ],
    [
        // Doc 16 FS-02: the layout of an email broke; it still goes out, in plain words.
        'category_key' => 'notify.workspace.email_plain',
        'family' => 'workspace',
        'label_i18n_key' => 'notifications.category.workspace_email_plain',
        'default_channels' => ['in_app', 'email'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc16',
    ],
    [
        // Doc 16 SEC-01: a change waits for a second person, and I may be it.
        'category_key' => 'notify.workspace.approval',
        'family' => 'workspace',
        'label_i18n_key' => 'notifications.category.workspace_approval',
        'default_channels' => ['in_app', 'email'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc16',
    ],

    // ── Doc 15 (Reports): files and schedules. The producer is Schedules\ReportDelivery; Document 16 takes the delivery over there.
    [
        // FR-16, B5-I05: the file somebody asked for is ready.
        'category_key' => 'notify.reports.export_ready',
        'label_i18n_key' => 'reports_exports.notify.export_ready',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc15',
    ],
    [
        // FS-04, EC-10: it could not be made after three tries, or it was refused.
        'category_key' => 'notify.reports.export_failed',
        'label_i18n_key' => 'reports_exports.notify.export_failed',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc15',
    ],
    [
        // FR-17: a scheduled report, to its recipients; the email carries a link and no number.
        'category_key' => 'notify.reports.delivered',
        'label_i18n_key' => 'reports_exports.notify.delivered',
        'default_channels' => ['in_app', 'email'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc15',
    ],
    [
        // FR-17, EC-06, FS-04: a schedule was paused, or a due time has no file. To its owner, or to those who can take it over.
        'category_key' => 'notify.reports.schedule_stopped',
        'label_i18n_key' => 'reports_exports.notify.schedule_stopped',
        'default_channels' => ['in_app'],
        'layer_model' => 'user',
        'owning_doc' => 'Doc15',
    ],
];
