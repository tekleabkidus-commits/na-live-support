<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Where a customer's data can stand (Doc 17 FR-15, T-05)
|------------------------------------------------------------------------------
| Every table of the system is named here, so that an erasure cannot forget one that is added
| later: tests/Feature/Privacy/PersonalDataMapTest.php stops the build on a table without a line,
| and on a line that says "erased" without a stage that does it.
|
| erased   a stage of the erasure (app/Domain/<module>/Privacy) empties or deletes it
| kept     it can hold something about a customer and stays; the reason is written beside it
| none     nothing about a customer stands in it, at most a random id
|
| The fields of the events on the bus are named in the same way, because an event repeats what
| was written and its row outlives the original by months:
|
| event_words   the field can hold somebody's words or address; the erasure empties it, in the
|               outbox and in the history (EraseEventWords), by the ids in the same event
| event_codes   ids, numbers, times, names of settings and words from a fixed list. A name that
|               means words in one event and a code in another is written with its event
*/

return [
    'erased' => [
        'customers', 'customer_identities', 'customer_identity_conflicts', 'customer_field_values', 'customer_marketing_suppressions', 'customer_block_cascade_items', 'customer_merge_snapshots', 'customer_notes', 'rg_flag_history',
        'conversations', 'messages', 'message_revisions', 'message_drafts', 'message_dead_letters', 'legal_hold_messages', 'form_flow_checkpoints', 'widget_visitor_contexts', 'telegram_acquisitions',
        'tickets', 'ticket_list_items', 'ticket_handoff_packets', 'ticket_merge_snapshots', 'ai_ticket_summaries', 'ai_decisions', 'sms_messages', 'surveys', 'survey_responses',
        'automation_rule_executions', 'inbox_notifications', 'notification_deliveries', 'kb_feedback', 'subject_exports',
        'message_uploads', // the names of files that staff chose in the reply box, and files that were never sent
        'parked_module_work', // whole messages that came while a channel was switched off
        'early_message_deletions', // the chat of a message that was deleted before it arrived
        'report_exports', // lists of tickets as a file, with names, subjects and numbers
        'ticket_bulk_jobs', // the reason or note that staff wrote for a batch
        // Copies: what `event_words` below names, the address in the last-seen mark of a suspended company, and a whole message in a job that failed for good.
        'events', 'outbox', 'tenant_cold_summaries', 'failed_jobs',
    ],

    'kept' => [
        'sms_optouts' => 'The number of somebody who said no. Without it the next SMS could go to them (decision D-9).',
        'audit_log' => 'Nobody can change an entry (N-13). What it says about an erased customer is masked wherever it is shown (EntryPresenter).',
        'audit_exports' => 'Packages of the log, deleted after three days; what is in them was masked when they were made.',
        'erasure_requests' => 'The proof of the erasure. The numbers and addresses that it searched by go with its last stage; those of a chat under a legal hold stay until a later erasure finishes it.',
        'erasure_stages' => 'Counts only: how many rows of each kind went.',
        'audit_investigations' => 'The name and the filters that an officer gave a saved search; the entries that it finds are masked like all others.',
        'audit_holds' => 'The reason of a hold is written by the company\'s own officers and says why data may not go.',
    ],

    'none' => [
        // Facts about how the team worked: ids, times, categories.
        'ticket_followers', 'ticket_message_anchors', 'ticket_bulk_job_items', 'routing_decisions', 'rescue_flags', 'sla_instances', 'sla_instance_stages', 'agent_assignment_stats', 'agent_statuses',
        'inbox_read_markers', 'inbox_selection_tokens', 'inbox_saved_views', 'inbox_user_prefs', 'automation_webhook_deliveries',
        // Reports: counts, times and ids of the facts behind them; the words of a ticket are read from the ticket when a list is shown.
        'report_touches', 'report_facts', 'reports_aggregates', 'report_state', 'report_checks', 'report_deliveries', 'report_preferences', 'report_dashboards', 'report_tv_screens', 'report_schedules',
        'report_team_memberships', 'report_calendars', 'report_wait_estimates', 'telegram_window_observations',
        // The audit log's own machinery.
        'audit_access_counts', 'audit_anchors', 'audit_chain', 'audit_chain_pending', 'audit_day_seals', 'audit_investigation_views', 'audit_verifications',
        // The company: its people, settings, texts and channels.
        'tenants', 'tenant_keys', 'tenant_provisioning_steps', 'tenant_quota_usage', 'tenant_sequences', 'tenant_settings', 'users', 'roles', 'user_departments', 'user_password_history', 'user_permission_overrides', 'user_recovery_codes', 'user_routing_capacity', 'user_skills',
        'pending_grants', 'personal_access_tokens', 'devices', 'auth_action_tokens', 'password_reset_tokens', 'sessions', 'webhook_credentials', 'vault_secrets',
        'departments', 'teams', 'team_members', 'queues', 'queue_members', 'queue_teams', 'business_calendars', 'business_calendar_holidays',
        'ai_config_versions', 'ai_kill_switches', 'automation_keyword_sets', 'automation_rules', 'automation_rule_revisions', 'automation_webhook_destinations', 'macros', 'sla_policies',
        'field_definitions', 'field_definition_options', 'forms', 'form_versions',
        'kb_articles', 'kb_article_variants', 'kb_article_versions', 'kb_categories', 'kb_chunks', 'kb_review_comments', 'kb_slug_history',
        'tenant_feature_flags', 'pending_changes', 'config_transfers', 'config_transfer_rows', 'theme_versions', 'theme_drafts', 'email_template_pins', 'brand_assets', 'staff_pictures', 'sender_domains',
        'tenant_languages', 'translation_overrides', 'translation_hits', 'notification_role_defaults', 'notification_user_prefs', 'notification_profiles',
        'sms_templates', 'sms_template_versions', 'sms_gateways', 'sms_routes', 'sms_broadcasts',
        'telegram_bots', 'telegram_business_connections', 'telegram_owner_phone_identities', 'telegram_flow_targets', 'telegram_menus', 'telegram_menu_versions', 'telegram_templates',
        'widgets', 'widget_config_versions', 'widget_health_counters', 'widget_beacon_samples',
        // The framework and lists that are the same for everybody.
        'migrations', 'jobs', 'job_batches', 'cache', 'cache_locks', 'ref_countries', 'ref_currencies', 'ref_languages', 'ref_timezones', 'ref_widget_bundles',
    ],

    'event_words' => [
        'csat.received' => 'comment',
        'ticket.escalated' => 'reason',
        'customer.suppression.set' => 'reason',
        'telegram.handoff_requested' => 'external_chat_id',
        'telegram.bot_blocked' => 'external_chat_id',
        'telegram.bot_unblocked' => 'external_chat_id',
    ],

    'event_codes' => [
        'action', 'action_key', 'actor_type', 'ai_usable', 'assigned_to', 'assignee_retained', 'attempt', 'attempts', 'audience', 'blocked_by', 'by', 'cap_minutes', 'category', 'cause',
        'change', 'changed', 'channel', 'circuit_state', 'complete', 'conversation_blocked', 'cost_accrued', 'count', 'created_source', 'currency', 'delivery', 'due_at', 'effect',
        'endpoint_ref', 'error_category', 'event', 'expires_at', 'field_keys', 'format', 'from_status', 'guard', 'has_comment', 'index', 'intent', 'ip_hash', 'is_off', 'key', 'kind',
        'lane', 'language', 'late_fired', 'matched', 'message_count', 'messages_held', 'messages_removed', 'month', 'new_device', 'new_health', 'new_priority', 'new_state', 'new_status',
        'ok', 'old_health', 'old_priority', 'old_state', 'old_status', 'origin', 'partitions_dropped', 'path', 'pending', 'permission', 'pinned', 'position', 'previous_path', 'provider',
        'queue', 'quota', 'readers', 'refused_count', 'release_at', 'reopened_count', 'requested_by', 'required_language', 'resolver_type', 'restored_status', 'retrieval_generation', 'routes_version',
        'score', 'sent', 'signature', 'skipped', 'source', 'spend', 'stage', 'state', 'status', 'storage_key', 'subject_source', 'subject_type', 'surface', 'task', 'template_ref',
        'threshold', 'threshold_percent', 'total', 'type', 'unblocked_by', 'user_ids', 'version', 'via', 'visitor_bucket', 'waited_seconds', 'waiting_count', 'window',
        // Modules, languages, texts, settings and sender addresses of the company (Doc 16).
        'applied', 'cascade_from', 'domain', 'failed', 'feature_key', 'is_customer_enabled', 'is_enabled', 'is_on', 'keys_changed', 'language_code',
        // A reason from a fixed list, or why a member of staff is away.
        'ticket.bulk_completed.failed', 'sms.broadcast.started.failed', 'sms.broadcast.progress.failed', 'sms.broadcast.completed.failed', 'sms.broadcast.canceled.failed',
        'auth.login.failed.reason', 'message.failed.reason', 'message.canceled.reason', 'ticket.escalation_rerouted.reason', 'ai.handoff.created.reason', 'agent.status_changed.reason',
        'rescue.flagged.reason', 'sms.queued.reason', 'sms.held.reason', 'sms.sent.reason', 'sms.delivered.reason', 'sms.undelivered.reason', 'sms.failed.reason', 'sms.skipped.reason',
        'sms.expired.reason', 'sms.receipt.noted.reason',
    ],
];
