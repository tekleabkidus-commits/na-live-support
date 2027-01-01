<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Audit matrix: how each audited action is classified (Doc 17 FR-03, FR-05, T-02, T-07)
|------------------------------------------------------------------------------
|
| `registries/audit-coverage.php` says WHICH actions exist and what their entry must carry. This
| file says what class each one has. They are two files so that a module adding its actions edits
| one small list here, and so that a join of two modules stays easy. The gate `audit-matrix`
| fails when a key is missing here, is listed twice, or has no sentence in lang/en and lang/am.
|
| high      Doc 03's high-risk classes and Doc 17's own sensitive actions. Goes to the security
|           feed, carries the shield, needs audit.view.
| standard  the routine trail. Shown in an object's own timeline to whoever may see the object.
|           A module may raise one entry to high when it writes it; it can never lower a high one.
|
| absent    entries about responsible gaming. Without customers.rg_flag.view they are not there at
|           all: not as a locked line, and not in the "n entries not visible to you" of a trace
|           (Doc 08 BR-03). Every other hidden entry is acknowledged by that count.
|
| identity  payload fields whose VALUE is the change (a phone that was linked). They are stored in
|           full; every other phone number or e-mail address in a payload is masked (FR-04).
|
| raise     one key whose entry becomes high when a payload field matches (BR-06: up, never down).
|
| exempt    keys without a test that writes them, with the reason. The gate prints this list.
|
*/

return [
    'high' => [
        // Doc 01: the company itself, its keys and limits.
        'tenant.state_changed', 'tenant.quota_changed', 'tenant.key_created', 'tenant.key_revoked', 'retention.completed',
        // Doc 02: access to the system.
        'auth.lockout.locked', 'auth.ip.blocked', 'auth.2fa.disabled', 'auth.2fa.reset_by_admin',
        'auth.token.created', 'auth.token.revoked', 'auth.service_account.created', 'auth.user.disabled',
        // Doc 03: who may do what.
        'rbac.role.created', 'rbac.role.updated', 'rbac.role.deleted', 'rbac.user.role_changed',
        'rbac.override.added', 'rbac.override.removed', 'rbac.override.expired',
        'rbac.highrisk.granted', 'rbac.highrisk.confirmed', 'rbac.highrisk.rejected',
        'org.department.access_granted', 'org.department.access_revoked',
        // Docs 04 and 05: a conversation or raw data leaves its screen, a bot changes hands.
        'conversation.transcript_exported', 'telegram.raw_updates_viewed', 'telegram.bot_registered', 'telegram.bot_archived',
        // Doc 08 SEC-02, SEC-04.
        'customer.identity.linked', 'customer.identity.unlinked', 'customer.merged', 'customer.unmerged',
        'customer.rg_flag.set', 'customer.rg_flag.cleared',
        'customer.export_requested', 'customer.exported', 'customer.erasure.initiated',
        // Doc 09 SEC-05.
        'ai.config.published', 'ai.config.rolled_back', 'ai.providers.switched', 'ai.killswitch.changed',
        // Doc 10 SEC-04.
        'kb.article.visibility_changed', 'kb.sanitizer.overridden',
        // Doc 12 SEC-06.
        'automation.rule.activated', 'automation.rule.deactivated', 'automation.webhook_destination.changed',
        'sla.policy.changed', 'field.deactivated', 'form.published',
        // Doc 13.
        'widget.config.published', 'widget.config.rolled_back', 'widget.allowlist.changed',
        'widget.secret.created', 'widget.secret.rotated', 'widget.bundle.pointer_changed',
        // Doc 14 SEC-04, FR-20.
        'sms.gateway.credential_replaced', 'sms.gateway.circuit_reset', 'sms.gateway.deleted',
        'sms.broadcast.launched', 'sms.optout.restored', 'sms.optout.exported', 'sms.hold_all.changed',
        // Doc 17 FR-18: the watchers are watched.
        'audit.export_requested', 'audit.exported', 'audit.export_downloaded', 'audit.access_summary',
        'audit.hold.created', 'audit.hold.released', 'audit.verified', 'audit.verify.mismatch', 'audit.retention.executed',
        'erasure.requested', 'erasure.review_updated', 'erasure.approved', 'erasure.rejected', 'erasure.canceled',
        'erasure.executed', 'erasure.rg_history_erased', 'erasure.stage_completed', 'erasure.stage_failed', 'erasure.retried', 'erasure.verified', 'erasure.report_downloaded',
        'subject_export.generated', 'subject_export.downloaded',
        // Docs 01 FS-03 and 05 FR-06.
        'tenant.read_only_changed', 'telegram.bot_mode_changed',
        // Doc 15: numbers and conversations leave the screen of the person who may see them.
        'report.dashboard.shared', 'report.tv.opened', 'report.tv.revoked', 'supervision.monitor_opened',
        'report.export.requested', 'report.export.downloaded', 'report.schedule.created', 'report.schedule.updated',
        'report.schedule.sent_now', 'report.delivery.sent',
        // Doc 16 SEC-01.
        'features.toggled', 'branding.published', 'notification.mandate_changed', 'config.exported', 'config.imported',
        'change.requested', 'change.decided', 'messaging.hold_all.changed',
    ],

    'standard' => [
        'tenant.provisioned', 'tenant.provisioning_step_failed', 'tenant.setting_changed', 'tenant.setting_write_conflict',
        'auth.login.succeeded', 'auth.login.failed', 'auth.logout', 'auth.lockout.unlocked',
        'auth.session.revoked', 'auth.session.revoked_others', 'auth.2fa.enrolment_started', 'auth.2fa.enabled',
        'auth.2fa.codes_regenerated', 'auth.2fa.challenge_failed', 'auth.password.reset_requested',
        'auth.password.reset_completed', 'auth.password.changed', 'auth.invite.issued', 'auth.invite.resent',
        'auth.invite.accepted', 'auth.user.created', 'auth.token.scope_denied',
        'agent.status_forced',
        'org.department.created', 'org.department.updated', 'org.department.reordered', 'org.department.deleted',
        'org.team.created', 'org.team.updated', 'org.team.deleted', 'org.team.member_added', 'org.team.member_removed',
        'org.queue.created', 'org.queue.updated', 'org.queue.strategy_changed', 'org.queue.boosts_changed', 'org.queue.tags_changed',
        'org.queue.reordered', 'org.queue.deactivated', 'org.queue.deleted', 'org.queue.member_added', 'org.queue.member_removed',
        'org.restructure.submitted', 'org.restructure.executed',
        'conversation.message_quarantined', 'conversation.lane_skipped', 'conversation.note_added', 'conversation.message_edited',
        'conversation.message_deleted', 'conversation.history_viewed', 'conversation.message_retried', 'conversation.message_parked',
        'conversation.message_redriven', 'conversation.blocked', 'conversation.unblocked', 'conversation.slot_freed',
        'conversation.customer_corrected', 'channel.health_changed',
        'telegram.bot_webhook_reregistered', 'telegram.health_rollup_changed', 'telegram.test_message_sent',
        'telegram.connection_confirmed', 'telegram.connection_rejected', 'telegram.window_expiry_simulated',
        'ticket.status_changed', 'ticket.created', 'ticket.subject_changed', 'ticket.assigned', 'ticket.priority_changed',
        'ticket.follower_added', 'ticket.follower_removed', 'ticket.tagged', 'ticket.untagged', 'ticket.tags_rewritten',
        'ticket.assignee_deactivated', 'ticket.merged', 'ticket.unmerged', 'ticket.split', 'ticket.unmerge_refused',
        'ticket.transferred', 'ticket.escalated', 'ticket.deescalated', 'ticket.spam_marked', 'ticket.spam_unmarked',
        'ticket.escalation_rerouted', 'ticket.bulk_completed',
        'inbox.view_shared', 'inbox.view_unshared', 'inbox.selection_executed', 'inbox.bulk_submitted', 'inbox.bulk_stop_requested',
        'customer.blocked', 'customer.unblocked', 'customer.updated', 'customer.fields_changed', 'customer.note.added',
        'customer.marketing_suppression.changed',
        'kb.article.created', 'kb.article.moved', 'kb.article.deleted', 'kb.article.translate_all_requested', 'kb.article.media_uploaded',
        'kb.variant.created', 'kb.variant.updated', 'kb.lock.taken_over', 'kb.variant.submitted', 'kb.variant.changes_requested',
        'kb.variant.published', 'kb.variant.self_published', 'kb.variant.unpublished', 'kb.variant.archived', 'kb.variant.unarchived',
        'kb.variant.restored', 'kb.variant.ai_translated', 'kb.variant.ai_requested', 'kb.variant.ai_drafted',
        'kb.category.created', 'kb.category.updated', 'kb.category.reassigned', 'kb.category.deleted',
        'kb.feedback.noted', 'kb.feedback.actioned', 'kb.review.commented', 'kb.review.resolved',
        'routing.pull_in.created', 'routing.pull_in.ended', 'routing.broadcast_sent', 'routing.manual_reassign', 'routing.starvation_boosted',
        'routing.rg_routed', 'routing.rg_queue_missing', 'routing.rescue.flagged', 'routing.rescue.auto_returned',
        'routing.orphan_moved', 'routing.engine_error_parked', 'routing.capacity_override.set', 'routing.capacity_override.removed',
        'user_skills.updated',
        'automation.keyword_set.changed', 'automation.rule.created', 'automation.rule.updated',
        'field.changed', 'field.value.changed', 'form.changed', 'form.submitted', 'macro.changed', 'hours.calendar.updated',
        'widget.identity.switched', 'widget.created', 'widget.updated', 'widget.test_mode.changed', 'widget.bundle_channel.changed',
        'sms.broadcast.created', 'sms.broadcast.updated', 'sms.broadcast.canceled',
        'sms.gateway.created', 'sms.gateway.updated', 'sms.gateway.circuit_changed', 'sms.dlr.unknown_provider_id',
        'sms.message.manually_queued', 'sms.message.released', 'sms.dlr.applied', 'sms.dlr.contradiction',
        'sms.optout.added', 'sms.optout.imported', 'sms.route.created', 'sms.route.updated', 'sms.route.deactivated',
        'sms.template.created', 'sms.template.updated', 'sms.template.published', 'sms.template.rolled_back',
        'sms.template.deleted', 'sms.template.test_sent',
        'audit.corrected', 'audit.investigation.saved', 'audit.investigation.shared', 'audit.investigation.deleted',
        // Docs 04, 05, 15 and 16.
        'conversation.file_uploaded', 'conversation.file_removed', 'conversation.file_blocked', 'telegram.menu_draft_saved',
        'telegram.menu_published', 'telegram.menu_restored', 'telegram.templates_published', 'report.dashboard.created',
        'report.dashboard.updated', 'report.dashboard.deleted', 'report.export.failed', 'report.export.refused',
        'report.export.canceled', 'report.schedule.paused', 'report.schedule.resumed', 'report.schedule.deleted',
        'report.delivery.failed', 'report.delivery.missed', 'conversation.transcript_emailed', 'branding.draft_discarded',
        'branding.draft_taken_over', 'branding.draft_imported', 'branding.asset_uploaded', 'branding.email_template_pinned',
        'branding.email_template_released', 'branding.sender_state_changed', 'languages.changed', 'translation.override_changed',
        'translation.own_text_changed', 'translation.orphans_removed', 'translation.imported', 'translation.exported',
        'notification.sms_consent_changed', 'notification.role_default_changed', 'staff.picture_removed',
    ],

    'absent' => [
        'customer.rg_flag.set', 'customer.rg_flag.cleared', 'routing.rg_routed', 'routing.rg_queue_missing', 'erasure.rg_history_erased',
    ],

    // The same for one entry of a key whose other entries are ordinary: this field with this value says "responsible gaming".
    'absent_when' => [
        'routing.engine_error_parked' => ['rg_held' => true, 'rg_check_failed' => true],
        'routing.manual_reassign' => ['from_queue_is_rg' => true, 'held' => true],
    ],

    'identity' => [
        'customer.identity.linked' => ['value'],
        'customer.identity.unlinked' => ['value'],
    ],

    'raise' => [
        // Doc 16 SEC-01: a security setting is not a routine setting.
        'tenant.setting_changed' => ['key' => ['auth.*', 'rbac.*', 'retention.*', 'audit.*', 'security.*', 'quota.*', 'tenant.outbound_webhook_secret', 'sms.hold_all_sends', 'messaging.hold_all_sends', 'sms.quota.*', 'sms.broadcast.*']],
        // Doc 11 SEC-06: a person takes a ticket out of the responsible-gaming queue by hand.
        'routing.manual_reassign' => ['from_queue_is_rg' => [true]],
    ],

    /*
     * NFR-06: the other registries, tied to this one. Each high-risk permission names the entries
     * that prove its use, each group of settings has the class of `tenant.setting_changed` for it,
     * and each notification names the entry behind it, or says why it has none. A new permission,
     * settings group or notification without a line here stops the build.
     */
    'permissions' => [
        'tickets.delete' => ['ticket.spam_marked'],
        'tickets.export' => ['conversation.transcript_exported'],
        'conversations.transcript.export' => ['conversation.transcript_exported'],
        'customers.identity.unlink' => ['customer.identity.unlinked'],
        'customers.merge' => ['customer.merged', 'customer.unmerged'],
        'customers.rg_flag.view' => ['audit.access_summary'],
        'customers.rg_flag.set' => ['customer.rg_flag.set', 'customer.rg_flag.cleared'],
        'customers.export' => ['customer.export_requested', 'customer.exported', 'sms.optout.exported'],
        'customers.delete' => ['customer.erasure.initiated', 'erasure.requested', 'erasure.approved', 'erasure.rejected'],
        'telegram.bots.manage' => ['telegram.bot_registered', 'telegram.bot_archived', 'telegram.raw_updates_viewed'],
        'telegram.connections.manage' => ['telegram.connection_confirmed', 'telegram.connection_rejected'],
        'webchat.widgets.configure' => ['widget.config.published', 'widget.allowlist.changed', 'widget.secret.rotated'],
        'sms.gateways.manage' => ['sms.gateway.credential_replaced', 'sms.gateway.circuit_reset', 'sms.broadcast.launched'],
        'ai.chatbot.configure' => ['ai.config.published'],
        'ai.guardrails.edit' => ['ai.config.published'],
        'ai.thresholds.edit' => ['ai.config.published'],
        'ai.killswitch' => ['ai.killswitch.changed'],
        'ai.providers.manage' => ['ai.providers.switched'],
        'automation.rules.activate' => ['automation.rule.activated', 'automation.rule.deactivated'],
        'forms.publish' => ['form.published'],
        'fields.manage' => ['field.changed', 'field.deactivated'],
        'sla.policies.edit' => ['sla.policy.changed'],
        'org.departments.manage' => ['org.department.created', 'org.department.deleted', 'org.restructure.executed'],
        'admin.users.manage' => ['auth.user.created', 'auth.invite.issued', 'rbac.user.role_changed'],
        'admin.users.disable' => ['auth.user.disabled'],
        'admin.roles.manage' => ['rbac.role.created', 'rbac.role.updated', 'rbac.role.deleted'],
        'admin.overrides.manage' => ['rbac.override.added', 'rbac.override.removed'],
        'admin.2fa.reset' => ['auth.2fa.reset_by_admin'],
        'reports.export' => ['report.export.requested', 'report.export.downloaded'],
        'reports.agents.individual' => ['report.export.requested', 'report.tv.opened'],
        'supervision.monitor' => ['supervision.monitor_opened', 'conversation.history_viewed'],
        'supervision.whisper' => ['conversation.note_added'],
        'supervision.agent_status.force' => ['agent.status_forced'],
        'settings.edit' => ['tenant.setting_changed'],
        'branding.edit' => ['branding.published'],
        'features.toggle' => ['features.toggled'],
        'audit.view' => ['audit.access_summary'],
        'audit.export' => ['audit.export_requested', 'audit.exported', 'audit.export_downloaded', 'audit.hold.created', 'audit.hold.released'],
        'apikeys.machine.manage' => ['auth.token.created', 'auth.token.revoked', 'auth.service_account.created'],
    ],
    // First part of a setting's name => the class of a change. A mixed group is standard here and names its high ones in `raise`.
    'settings' => [
        'auth' => 'high', 'rbac' => 'high', 'retention' => 'high', 'audit' => 'high', 'quota' => 'high',
        'tenant' => 'standard', 'ops' => 'standard', 'messaging' => 'standard', 'media' => 'standard', 'tickets' => 'standard',
        'telegram' => 'standard', 'inbox' => 'standard', 'ai' => 'standard', 'kb' => 'standard', 'routing' => 'standard',
        'csat' => 'standard', 'widget' => 'standard', 'sms' => 'standard',
    ],
    'notifications' => [
        'notify.customers.merge_completed' => 'customer.merged',
        'notify.customers.export_ready' => 'customer.exported',
        'notify.telegram.connection_state' => 'telegram.connection_confirmed',
        'notify.telegram.misconfigured_source' => 'telegram.health_rollup_changed',
        'notify.telegram.connection_pending' => 'none: Telegram asks, a person answers, and the answer is the entry',
        'notify.telegram.connection_flap_digest' => 'none: a digest of connection changes that have their own entries',
        'notify.telegram.window_closing' => 'none: a reminder of the clock, nothing changes',
        'notify.telegram.webhook_silent' => 'telegram.health_rollup_changed',
        'notify.inbox.assignment' => 'ticket.assigned',
        'notify.inbox.mention' => 'conversation.note_added',
        'notify.inbox.follower' => 'ticket.follower_added',
        'notify.inbox.escalation' => 'ticket.escalated',
        'notify.inbox.sla_warning' => 'none: a reminder of the clock, nothing changes',
        'notify.inbox.window_closing' => 'none: a reminder of the clock, nothing changes',
        'notify.inbox.bulk_completed' => 'ticket.bulk_completed',
        'notify.inbox.reply_failed' => 'none: the delivery state of the message is the record',
        'notify.ai.killswitch_changed' => 'ai.killswitch.changed',
        'notify.ai.quota_80' => 'none: a counter passed a line, nothing changes',
        'notify.ai.anomaly' => 'none: an observation, nothing changes',
        'notify.ai.digest' => 'none: a report, nothing changes',
        'notify.kb.review_requested' => 'kb.variant.submitted',
        'notify.kb.changes_requested' => 'kb.variant.changes_requested',
        'notify.kb.lock_taken_over' => 'kb.lock.taken_over',
        'notify.routing.broadcast' => 'routing.broadcast_sent',
        'notify.routing.no_skill_match' => 'none: an observation, nothing changes',
        'notify.routing.rescue_flagged' => 'routing.rescue.flagged',
        'notify.routing.pull_in_recurring' => 'routing.pull_in.created',
        'notify.automation.rule' => 'none: the rule run is on record in automation_executions',
        'notify.sms.cost_threshold' => 'none: a counter passed a line, nothing changes',
        'notify.sms.gateway_health' => 'sms.gateway.circuit_changed',
        'notify.security.staff_sms' => 'auth.2fa.reset_by_admin',
        'notify.inbox.reopened' => 'ticket.status_changed',
        'notify.inbox.pulled_in' => 'routing.pull_in.created',
        'notify.sms.broadcast_finished' => 'sms.broadcast.launched',
        'notify.automation.problem' => 'none: the stopped rule or webhook is on record in its own history',
        'notify.workspace.quota' => 'none: a counter passed a line, nothing changes',
        'notify.workspace.sender' => 'branding.sender_state_changed',
        'notify.workspace.email_plain' => 'none: an observation, the email still goes out',
        'notify.workspace.approval' => 'change.requested',
        'notify.reports.export_ready' => 'report.export.requested',
        'notify.reports.export_failed' => 'report.export.failed',
        'notify.reports.delivered' => 'report.delivery.sent',
        'notify.reports.schedule_stopped' => 'report.schedule.paused',
    ],

    'exempt' => [
        'routing.capacity_override.set' => 'Doc 11: the screen for a personal ticket limit is not built, nothing writes it yet',
        'routing.capacity_override.removed' => 'Doc 11: the screen for a personal ticket limit is not built, nothing writes it yet',
        'user_skills.updated' => 'Doc 11: the screen for skills is not built, nothing writes it yet',
        'tenant.quota_changed' => 'Doc 01: a limit is a setting (quota.*); its change is tenant.setting_changed, raised to high',
        'sms.hold_all.changed' => 'Doc 14: the switch is the setting sms.hold_all_sends; its change is tenant.setting_changed, raised to high',
        'widget.bundle.pointer_changed' => 'Doc 13: a release of the widget for every company, from the console; it belongs to no company log, stands in ref_widget_bundles and in the application log',
    ],
];
