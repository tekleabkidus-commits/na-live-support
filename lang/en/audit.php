<?php

declare(strict_types=1);

/*
| Doc 17: the audit log's pages, exports and embedded histories. The phrases of the actions
| themselves are in audit_actions.php; the privacy pages are in privacy.php.
*/

return [
    'erased_customer' => 'Erased customer',

    'nav' => ['audit' => 'Audit log', 'privacy' => 'Privacy requests'],

    'shell' => [
        'nav_backoffice' => 'Backoffice', 'nav_organization' => 'Organization', 'nav_people' => 'People & roles', 'nav_channels' => 'Channels',
        'nav_kb' => 'Knowledge base', 'nav_workflow' => 'Workflow', 'nav_widgets' => 'Web chat widget', 'nav_sms_channel' => 'SMS', 'nav_sms_settings' => 'SMS settings',
        'title' => 'Audit log', 'subtitle' => 'What happened in this system, by whom and why.', 'sections' => 'Audit log sections',
        'tab_log' => 'Entries', 'tab_investigations' => 'Investigations', 'tab_holds' => 'Legal holds', 'tab_exports' => 'Exports', 'tab_integrity' => 'Integrity',
        'break_title' => 'The audit log of :day does not match its seal.',
        'break_more' => ':count days do not match their seals. The latest is :day.',
        'break_body' => 'An entry of that day may have been changed outside this system. Do not repair anything. Follow the runbook "audit-mismatch": compare with a backup and the outside anchor first.',
        'break_link' => 'Show the days',
        'small_screen' => 'This page needs a wider screen. You can read it here, but filters and tables work best from tablet size up.',
    ],

    'common' => [
        'loading' => 'Loading…', 'error' => 'This could not be loaded. What you see may be old.', 'retry' => 'Try again', 'cancel' => 'Cancel', 'close' => 'Close', 'save' => 'Save',
        'more' => 'Load more', 'copy' => 'Copy', 'copied' => 'Copied', 'required' => 'required', 'none' => 'None', 'utc' => ':time UTC', 'reference' => 'Reference :id',
        'denied' => 'You no longer have access to this.', 'invalid' => 'Check the marked fields.',
        'reason' => 'Reason', 'reason_hint' => 'At least 5 characters. It becomes part of the audit log and cannot be changed later.',
        'high' => 'High visibility', 'high_hint' => 'A sensitive action. Only people with the audit permission see it.',
        'masked_hint' => 'Hidden because it is personal data. The log keeps only that it changed.',
        'sealed' => 'Sealed', 'pending' => 'Not sealed yet', 'mismatch' => 'Does not match its seal',
        'old' => 'Before', 'new' => 'After', 'empty_value' => 'empty', 'kept' => ':count unchanged', 'not_recorded' => 'not recorded',
        'id' => 'Entry', 'open_object' => 'Open',
    ],

    'actor' => [
        'staff' => 'Staff', 'system' => 'System', 'ai' => 'AI', 'api_key' => 'Service account', 'customer' => 'Customer', 'platform_admin' => 'Platform',
        'for' => 'for :name', 'unknown' => 'Unknown',
    ],

    'module' => [
        'ai' => 'AI', 'audit' => 'Audit log', 'auth' => 'Sign-in', 'automation' => 'Automation', 'conversation' => 'Conversations', 'customer' => 'Customers',
        'forms' => 'Forms, fields and surveys', 'inbox' => 'Inbox', 'kb' => 'Knowledge base', 'macro' => 'Macros', 'org' => 'Organization', 'privacy' => 'Privacy requests',
        'rbac' => 'Roles and permissions', 'routing' => 'Routing', 'settings' => 'Settings', 'sla' => 'SLA', 'sms' => 'SMS', 'telegram' => 'Telegram', 'ticket' => 'Tickets', 'widget' => 'Web chat widget',
        'branding' => 'Look and emails', 'languages' => 'Languages and texts', 'reports' => 'Reports and live floor',
    ],

    'object' => [
        'customer' => 'Customer', 'ticket' => 'Ticket', 'conversation' => 'Conversation', 'message' => 'Message', 'message_dead_letter' => 'Undelivered message',
        'user' => 'Staff member', 'role' => 'Role', 'permission_grant' => 'Permission change', 'personal_access_token' => 'API token', 'department' => 'Department', 'team' => 'Team', 'queue' => 'Queue',
        'kb_article' => 'Article', 'kb_article_variant' => 'Article translation', 'kb_article_version' => 'Article version', 'kb_category' => 'Article category', 'kb_feedback' => 'Article feedback', 'kb_review_comment' => 'Review comment',
        'automation_rule' => 'Automation rule', 'automation_keyword_set' => 'Keyword set', 'automation_webhook_destination' => 'Webhook destination', 'sla_policy' => 'SLA policy', 'calendar' => 'Business hours',
        'form' => 'Form', 'field_definition' => 'Field', 'macro' => 'Macro', 'widget' => 'Web chat widget', 'inbox_saved_view' => 'Saved view', 'ticket_bulk_job' => 'Bulk action',
        'sms_template' => 'SMS template', 'sms_gateway' => 'SMS gateway', 'sms_route' => 'SMS route', 'sms_broadcast' => 'SMS broadcast', 'sms_message' => 'SMS', 'sms_optout' => 'SMS opt-out',
        'telegram_bot' => 'Telegram bot', 'telegram_business_connection' => 'Telegram business connection', 'ai_config_version' => 'AI configuration',
        'tenant' => 'Company', 'tenant_key' => 'Encryption key', 'tenant_setting' => 'Setting', 'partition' => 'Archive month',
        'audit_entry' => 'Audit entry', 'audit_export' => 'Audit export', 'audit_hold' => 'Legal hold', 'audit_investigation' => 'Investigation', 'audit_verification' => 'Integrity check',
        'erasure_request' => 'Erasure request', 'subject_export' => 'Customer data export',
        'message_upload' => 'Uploaded file', 'inbox_selection_token' => 'Selected tickets', 'channel' => 'Channel', 'ai_kill_switch' => 'AI off switch', 'ref_widget_bundle' => 'Version of the web chat', 'sms_settings' => 'SMS settings',
        'report_dashboard' => 'Dashboard', 'report_export' => 'Report file', 'report_schedule' => 'Scheduled report', 'report_tv_screen' => 'Wall screen', 'feature_flag' => 'Module', 'stop_control' => 'Stop switch',
        'pending_change' => 'Change that waits for a second person', 'config_transfer' => 'Settings file', 'notification_default' => 'Notification setting', 'theme' => 'Look', 'brand_asset' => 'Logo or picture', 'email_template' => 'Email text',
        'sender_domain' => 'Sender address', 'tenant_language' => 'Language', 'translation_override' => 'Own wording', 'operator_text' => 'Text',
    ],

    'log' => [
        'sub' => 'Who did what, when and why. Entries can be read, never changed.',
        'filters' => 'Filters', 'clear' => 'Clear filters', 'more_filters' => 'More filters', 'fewer_filters' => 'Fewer filters',
        'period' => 'Period', 'any_time' => 'Any time', 'today' => 'Today', 'days_7' => 'Last 7 days', 'days_30' => 'Last 30 days', 'quarter' => 'This quarter', 'custom' => 'Choose days',
        'from' => 'From', 'to' => 'To', 'utc_days' => 'Days are UTC days, like the seals.',
        'action' => 'Action', 'any_action' => 'Any action', 'actions_chosen' => ':count actions', 'search_actions' => 'Search actions', 'no_actions' => 'No action matches ":q".', 'whole_module' => 'All of :module',
        'who' => 'Who', 'anyone' => 'Anyone', 'search_people' => 'Search by name', 'no_people' => 'Nobody by that name.',
        'actor_type' => 'Kind of actor', 'any' => 'Any',
        'object_type' => 'Kind of object', 'object' => 'Object ID or name', 'object_hint' => 'For example #1042, or an ID you copied.',
        'visibility' => 'Visibility', 'only_high' => 'High visibility only', 'only_standard' => 'Standard only',
        'ip' => 'IP address', 'has_reason' => 'With a reason', 'yes' => 'Yes', 'no' => 'No', 'trace' => 'Trace ID',
        'count' => ':count entries', 'count_one' => '1 entry', 'count_capped' => ':count+ entries',
        'save' => 'Save as investigation', 'export' => 'Export', 'opened' => 'Investigation: :name',
        'time' => 'Time', 'actor' => 'Who', 'what' => 'Action', 'where' => 'Object', 'change' => 'Change', 'expand' => 'Show details of this entry', 'collapse' => 'Hide details of this entry',
        'changes_more' => ':first and :count more',
        'empty' => 'No entries yet.', 'empty_hint' => 'Every change that staff, the system or the AI makes appears here.',
        'no_match' => 'No entry matches these filters.', 'no_match_hint' => 'Take a filter away or choose a longer period.',
        'table' => 'Audit entries, newest first', 'details' => 'Details', 'metadata' => 'Technical details', 'related' => 'Also about',
        'action_key' => 'Action key', 'browser' => 'Browser', 'open_trace' => 'Show everything from the same request',
        'corrects' => 'Corrects an earlier entry', 'corrects_link' => 'Show the entry it corrects', 'flawed' => 'This entry was written without a required field. It is kept and marked instead of being lost.',
        'expanded' => 'Details shown.', 'loaded' => ':count more entries loaded.',
        'day_sealed' => 'Sealed :time · :entries', 'day_adopted' => 'Sealed later, when the seal was introduced', 'day_removed' => ':count removed by retention', 'day_pending' => 'Not sealed yet. A day is sealed shortly after midnight UTC.',
        'day_break' => 'Does not match its seal at position :position. See the runbook "audit-mismatch".',
    ],

    'trace' => [
        'title' => 'Everything from one request', 'sub' => 'Oldest first. One request can touch several objects.',
        'hidden' => ':count entries of this request are not visible to you.', 'more' => ':count more entries of this request are not on this page. Use the filters to see them.', 'hidden_one' => '1 entry of this request is not visible to you.', 'empty' => 'Nothing from this request is visible to you.',
    ],

    'investigations' => [
        'title' => 'Investigations', 'sub' => 'Saved filters. What is saved is the question, so the answer is always up to date.',
        'name' => 'Name', 'name_hint' => 'For example: Responsible gaming changes, first quarter', 'shared' => 'Shared', 'personal' => 'Only for me', 'share_label' => 'Share with everybody who may read the audit log', 'owner' => 'Owner', 'mine' => 'You',
        'filters' => 'Filters', 'no_filters' => 'All entries', 'new' => ':count new entries', 'new_one' => '1 new entry', 'new_capped' => ':count+ new entries', 'no_new' => 'Nothing new since you looked', 'never' => 'Not opened yet',
        'open' => 'Open', 'export' => 'Export', 'rename' => 'Rename', 'share' => 'Share', 'unshare' => 'Stop sharing', 'delete' => 'Delete',
        'delete_title' => 'Delete this investigation?', 'delete_body' => 'Only the saved filters go. No audit entry is touched.',
        'save_title' => 'Save these filters', 'empty' => 'No investigations yet.', 'empty_hint' => 'Filter the entries, then choose "Save as investigation".', 'go' => 'Go to the entries', 'saved' => 'Saved as ":name".', 'table' => 'Saved investigations',
    ],

    'holds' => [
        'title' => 'Legal holds', 'sub' => 'What a hold covers is not removed by retention, and it is not erased without a written decision.',
        'active' => 'Active', 'released' => 'Released', 'create' => 'New hold', 'scope' => 'What to hold',
        'scope_tenant' => 'Everything of this company', 'scope_actor' => 'Everything one person did', 'scope_object' => 'Everything about one object', 'scope_range' => 'Everything in a period',
        'actor' => 'Person', 'object_type' => 'Kind of object', 'object_id' => 'ID of the object', 'object_id_hint' => 'Copy it from an entry of the log.', 'from' => 'First day', 'to' => 'Last day', 'days_optional' => 'You can also limit the hold to a period.',
        'covers' => 'Entries covered: :count', 'covers_about' => 'Entries covered: about :count', 'count_exactly' => 'Count exactly', 'preview' => 'What this hold covers now', 'grows' => 'New entries that match are held as well.',
        'reason_label' => 'Why is this held?', 'confirm' => 'Create hold', 'created_by' => 'Created by :name', 'released_by' => 'Released by :name',
        'release' => 'Release', 'release_title' => 'Release this hold?', 'release_body' => 'Afterwards retention may remove these entries when they are old enough, and an erasure no longer stops here.', 'release_reason' => 'Why is it released?', 'already_released' => 'This hold was already released.',
        'empty' => 'No active holds.', 'empty_hint' => 'Create one when a lawyer or regulator asks you to keep data.', 'empty_released' => 'No released holds.', 'table' => 'Legal holds', 'since' => 'Since', 'period' => ':from to :to', 'created' => 'The hold is active.', 'was_released' => 'The hold was released.',
    ],

    'exports' => [
        'title' => 'Exports', 'sub' => 'Each export is a zip with a watermark, its parameters and a SHA-256 of every file. Asking for one, building it and downloading it are entries in the log.',
        'create' => 'New export', 'source' => 'What to export', 'filters' => 'Entries that match the filters', 'investigation' => 'Investigation', 'object' => 'History of one object', 'verification' => 'Integrity report only',
        'format' => 'Files', 'csv' => 'CSV, all entries', 'pdf' => 'PDF for reading, the first :count entries', 'with_verification' => 'Add the signed integrity report', 'start' => 'Start export',
        'status' => 'Status', 'queued' => 'Waiting', 'running' => 'Being built', 'ready' => 'Ready', 'failed' => 'Failed', 'expired' => 'Expired',
        'ready_until' => 'Can be downloaded until :time', 'download' => 'Download', 'only_owner' => 'Only :name can download it', 'entries' => 'Entries: :count', 'manifest' => 'Checksum of the manifest',
        'failed_hint' => 'It did not finish. Reference :reference', 'no_permission' => 'The person who asked no longer has the permission.', 'again' => 'Try again', 'expired_hint' => 'The file is gone. Export again if you need it.',
        'empty' => 'No exports yet.', 'by' => 'Asked by', 'when' => 'Asked', 'table' => 'Exports of the audit log', 'started' => 'The export has started. It appears here when it is ready.', 'all' => 'All entries',
    ],

    'export' => [
        'title' => 'Audit log export', 'watermark' => 'Exported by :name on :at. Export :id. Confidential.', 'parameters' => 'What was asked', 'verification' => 'Integrity report', 'entries' => 'Entries (:count)',
        'cut' => 'This document shows the first :shown of :count entries. The CSV file has all of them.',
        'columns' => ['time' => 'Time (UTC)', 'actor' => 'Who', 'action' => 'Action', 'object' => 'Object', 'change' => 'Change', 'reason' => 'Reason'],
    ],

    'verification' => [
        'summary' => [
            'ok' => 'All :days days match their seals. :entries entries were checked.',
            'pending' => ':days days were looked at and :entries entries were checked. Some days are not sealed yet; the others match their seals.',
            'mismatch' => 'At least one of :days days does not match its seal. :entries entries were checked.',
        ],
        'not_checked' => 'Not checked in this report: the days from :from up to, but not including, :before. One report covers 400 days; ask for the older days in a report of their own.',
        'anchors_waiting' => ':count seals have not reached the outside anchor yet.',
        'columns' => ['day' => 'Day (UTC)', 'state' => 'Result', 'entries' => 'Entries', 'removed' => 'Removed by retention', 'seal' => 'Seal'],
        'state' => ['ok' => 'Matches', 'pending' => 'Not sealed yet', 'mismatch' => 'Does not match'],
        'retroactive' => 'sealed later',
        'kind' => [
            'entry_changed' => 'an entry was changed', 'link_missing' => 'a link is missing', 'link_changed' => 'a link was changed', 'entry_missing' => 'an entry is missing',
            'entry_without_link' => 'an entry is not in the chain', 'seal_changed' => 'the seal was changed', 'seal_differs' => 'the entries do not add up to the seal',
        ],
    ],

    'integrity' => [
        'title' => 'Integrity', 'sub' => 'Every day gets a seal that depends on all its entries and on the seal before it. A change to an old entry breaks it.',
        'days' => 'Days', 'day' => 'Day (UTC)', 'state' => 'Seal', 'entries' => 'Entries', 'sealed_at' => 'Sealed', 'anchor' => 'Outside anchor', 'anchored' => 'Stored outside', 'not_anchored' => 'Waiting', 'no_anchor' => 'Not set up',
        'anchor_off' => 'No outside anchor is set up. The seals are kept only in this system.', 'anchor_ok' => 'Seals are stored outside this system. Last day: :day.', 'anchor_waiting' => ':count seals are waiting for the outside anchor.',
        'checks' => 'Last checks', 'check_when' => 'When', 'check_range' => 'Days', 'check_result' => 'Result', 'check_by' => 'Started by', 'no_checks' => 'No check yet. One runs every night.',
        'trigger' => ['nightly' => 'Nightly check', 'command' => 'A person', 'export' => 'An export', 'erasure' => 'An erasure', 'retention' => 'Automatic deletion'],
        'verify' => 'Check now', 'verify_from' => 'First day', 'verify_to' => 'Last day', 'verify_started' => 'The check has started. The result appears under "Last checks".', 'report' => 'Get the signed report',
        'result' => ['ok' => 'Matches', 'pending' => 'Matches, some days are not sealed yet', 'mismatch' => 'Does not match: :day, position :position'], 'table_days' => 'Seals by day', 'table_checks' => 'Last integrity checks',
    ],

    'history' => [
        'title' => 'History', 'empty' => 'No recorded changes yet.', 'elided' => 'An entry here needs additional permission.', 'elided_on' => 'An entry of :day needs additional permission.',
        'by' => 'by :name', 'same_request' => 'What else happened in this request', 'show_change' => 'Show what changed', 'hide_change' => 'Hide what changed', 'open_log' => 'Open in the audit log',
        'last_changed' => 'Last changed by :name, :time', 'never_changed' => 'Default, never changed', 'older' => 'Show older entries', 'trace_hidden' => ':count more entries of this request are not visible to you.',
    ],
];
