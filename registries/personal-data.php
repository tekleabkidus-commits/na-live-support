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
*/

return [
    'erased' => [
        'customers', 'customer_identities', 'customer_identity_conflicts', 'customer_field_values', 'customer_marketing_suppressions', 'customer_block_cascade_items', 'customer_merge_snapshots', 'customer_notes', 'rg_flag_history',
        'conversations', 'messages', 'message_revisions', 'message_drafts', 'message_dead_letters', 'legal_hold_messages', 'form_flow_checkpoints', 'widget_visitor_contexts', 'telegram_acquisitions',
        'tickets', 'ticket_list_items', 'ticket_handoff_packets', 'ticket_merge_snapshots', 'ai_ticket_summaries', 'ai_decisions', 'sms_messages', 'surveys', 'survey_responses',
        'automation_rule_executions', 'inbox_notifications', 'kb_feedback', 'subject_exports',
        // Only an address in them: of a chat in three events and in the last-seen mark of a suspended company, and a whole message in a job that failed for good.
        'events', 'outbox', 'tenant_cold_summaries', 'failed_jobs',
    ],

    'kept' => [
        'sms_optouts' => 'The number of somebody who said no. Without it the next SMS could go to them (decision D-9).',
        'audit_log' => 'Nobody can change an entry (N-13). What it says about an erased customer is masked wherever it is shown (EntryPresenter).',
        'audit_exports' => 'Packages of the log, deleted after three days; what is in them was masked when they were made.',
        'erasure_requests' => 'The proof of the erasure. The numbers and addresses that it searched by go with its last stage; those of a chat under a legal hold stay until a later erasure finishes it.',
        'erasure_stages' => 'Counts only: how many rows of each kind went.',
        'audit_holds' => 'The reason of a hold is written by the company\'s own officers and says why data may not go.',
    ],

    'none' => [
        // Facts about how the team worked: ids, times, categories.
        'ticket_followers', 'ticket_message_anchors', 'ticket_bulk_jobs', 'ticket_bulk_job_items', 'routing_decisions', 'rescue_flags', 'sla_instances', 'sla_instance_stages', 'agent_assignment_stats', 'agent_statuses',
        'inbox_read_markers', 'inbox_selection_tokens', 'inbox_saved_views', 'inbox_user_prefs', 'automation_webhook_deliveries',
        // The audit log's own machinery.
        'audit_access_counts', 'audit_anchors', 'audit_chain', 'audit_chain_pending', 'audit_day_seals', 'audit_investigation_views', 'audit_investigations', 'audit_verifications',
        // The company: its people, settings, texts and channels.
        'tenants', 'tenant_keys', 'tenant_provisioning_steps', 'tenant_quota_usage', 'tenant_sequences', 'tenant_settings', 'users', 'roles', 'user_departments', 'user_password_history', 'user_permission_overrides', 'user_recovery_codes', 'user_routing_capacity', 'user_skills',
        'pending_grants', 'personal_access_tokens', 'devices', 'auth_action_tokens', 'password_reset_tokens', 'sessions', 'webhook_credentials', 'vault_secrets',
        'departments', 'teams', 'team_members', 'queues', 'queue_members', 'queue_teams', 'business_calendars', 'business_calendar_holidays',
        'ai_config_versions', 'ai_kill_switches', 'automation_keyword_sets', 'automation_rules', 'automation_rule_revisions', 'automation_webhook_destinations', 'macros', 'sla_policies',
        'field_definitions', 'field_definition_options', 'forms', 'form_versions',
        'kb_articles', 'kb_article_variants', 'kb_article_versions', 'kb_categories', 'kb_chunks', 'kb_review_comments', 'kb_slug_history',
        'sms_templates', 'sms_template_versions', 'sms_gateways', 'sms_routes', 'sms_broadcasts',
        'telegram_bots', 'telegram_business_connections', 'telegram_owner_phone_identities', 'telegram_flow_targets', 'telegram_menus', 'telegram_menu_versions', 'telegram_templates',
        'widgets', 'widget_config_versions', 'widget_health_counters', 'widget_beacon_samples',
        // The framework and lists that are the same for everybody.
        'migrations', 'jobs', 'job_batches', 'cache', 'cache_locks', 'ref_countries', 'ref_currencies', 'ref_languages', 'ref_timezones', 'ref_widget_bundles',
    ],
];
