<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Foundation strings — English (Doc 01 FR-09, §14; C-08; invariant N-03)
|------------------------------------------------------------------------------
|
| Every user-visible string the foundation produces: state banners, provisioning
| step labels, error titles. Nothing user-visible is a literal anywhere in the
| codebase — the string-lint gate enforces that for templates, and these keys are
| where the text actually lives.
|
| Fallback chain (§14): user language → tenant default → English. English is the
| terminal fallback, so this file must be COMPLETE; lang/am may lag it during
| translation, and a missing Amharic key degrades to English rather than to a
| visible key name.
|
*/

return [
    'tenant' => [
        'banner' => [
            // FR-05: a non-dismissable banner on any permitted surface. Announced via
            // role="status" per §13, so the wording has to stand alone without the
            // visual context of the banner.
            'provisioning' => 'This workspace is being set up. Some features are not available yet.',
            'suspended' => 'This workspace is suspended. Incoming messages are still being received and saved, but no replies can be sent. Please contact your account manager.',
            'archived' => 'This workspace is archived and can no longer be changed.',
            'active' => '',
        ],
        'state_name' => [
            'provisioning' => 'being set up',
            'active' => 'active',
            'suspended' => 'suspended',
            'archived' => 'archived',
        ],
        'state_forbidden' => 'This workspace is :state, so this action is not available.',
    ],

    'error' => [
        'identity_already_linked' => 'Identity already linked',
        'media_not_servable' => 'Media not servable',
        'kb_lock_held' => 'Someone else is editing this article',
        'kb_save_conflict' => 'The article changed since your last save',
        'kb_category_has_articles' => 'The category still holds articles',
        'routing_refused' => 'The routing operation was refused',
        'telegram_unavailable' => 'Telegram did not accept the request',
        'telegram_save_conflict' => 'Somebody else changed this meanwhile',
        // Doc 16 FR-12, FS-03
        'feature_disabled' => 'This part is switched off',
        'feature_disabled_detail' => ':module is switched off for this workspace. Nothing was deleted; it works again when it is switched on.',
        'configuration_refused' => 'The change was not made',
        'switches_unavailable' => 'The switches cannot be changed now',
        'mail_unavailable' => 'The email could not be sent',
        'emergency_read_only' => 'Read-only mode is on',
        // Titles for the RFC 9457 `code` enum (T-07). Short, human, and safe to
        // translate — clients branch on `code`, never on these.
        'quota_exceeded' => 'Usage limit reached',
        'tenant_state_forbidden' => 'Not available for this workspace',
        'unregistered_setting' => 'Unknown setting',
        'setting_write_conflict' => 'Someone else changed this first',
        'invalid_pagination' => 'Invalid page request',
        'validation_failed' => 'Some details need fixing',
        // Doc 02 SEC-06: refused because the request arrived over cleartext.
        'invalid_credentials' => 'Sign-in failed',
        'rate_limited' => 'Too many attempts',
        'insecure_transport' => 'Secure connection required',
        'insecure_transport_detail' => 'This service is only available over an encrypted connection. Reconnect using https and try again.',
        // Doc 02 FR-20: the bearer surface's closed code set (step-9 ruling).
        'invalid_token' => 'Invalid API token',
        'token_expired' => 'API token expired',
        'insufficient_scope' => 'Missing permission',
        'forbidden' => 'Not permitted',
        // Doc 02 FR-21/AC-06: widget session refused — origin or ancestor off-list.
        'origin_not_allowed' => 'This site can\'t use this chat widget',
        // Doc 02 FR-23/FR-24/AC-07: webhook second-credential refusal.
        'webhook_rejected' => 'Webhook request rejected',
        // Doc 04 FS-05: re-drive attempted on an item that is no longer parked.
        'dead_letter_not_parked' => 'Already re-driven',
        'dead_letter_line_closed' => 'The support account is not connected',
        // Doc 04 FR-13: a manual retry on a message that has not failed.
        'message_not_failed' => 'Not a failed message',
        // Doc 07 FR-06/AC-02: the saved-view surface (S07 step 4).
        'view_filters_invalid' => 'View filters not recognised',
        'read_only_view' => 'Shared views are read-only',
        'view_not_found' => 'View not found',
        'resource_not_found' => 'Not found',
        'reopen_confirmation_required' => 'The ticket is resolved — confirm to reopen and send',
        'transition_rejected' => 'The status change was refused',
        'conversation_blocked' => 'This conversation cannot receive replies',
        'queued_send_owner_mismatch' => 'This waiting message belongs to another person and was not sent',
        'file_refused' => 'This file cannot be sent',
        'file_gone' => 'A file of this reply is not there any more — nothing was sent. Add the file again',
        'revision_refused' => 'The sent message was not changed',
        'idempotency_key_reused' => 'This send was already used for a different message — nothing was sent',
        'transition_not_applied' => 'The status change was not applied',
        'already_claimed' => 'Someone claimed this ticket first',
        'operation_refused' => 'This action is not available for this ticket.',
        'open_ticket_exists' => 'This conversation already has an open ticket',
        'blank_variable' => 'A placeholder in the reply is not filled in — nothing was sent',
    ],

    // FS-03: the emergency read-only mode.
    'read_only' => [
        'banner' => 'Read-only mode. You can read everything, but nothing can be changed or sent from here right now. Only stopping the AI, holding all messages and canceling a group SMS still work. Messages from customers still arrive and are saved.',
        'refused' => 'The workspace is in read-only mode while a problem is being looked into. Nothing was changed. Try again later.',
    ],

    // The platform owner's console commands (docs/DEPLOY-LARAVEL-CLOUD.md, "Stop or start a company").
    'command' => [
        'unknown_company' => 'Nothing was done. There is no company ":company". Give its short id, for example best-bets.',
        'ask_reason' => 'Why? This is written in the audit trail',
        'reason_missing' => 'Nothing was done. Say why with --reason="...". It is written in the audit trail.',
        'ask_name' => 'Type the company name ":name" to confirm',
        'name_differs' => 'Nothing was done. To confirm, add the exact company name: --confirm-name=":name".',
        'not_from_here' => 'Nothing was done. ":name" is :state now, and this step is not possible from there.',
        'read_only_usage' => 'Nothing was done. Write on or off, and then either one company or --all. Example: tenant:read-only on best-bets --reason="..."',
        'read_only_failed' => '":name" could not be changed. The details are in the log. Run the same command again.',
        'read_only_now' => [
            'on' => '":name" is in read-only mode. Staff can read, nothing can be changed. Messages from customers still arrive.',
            'off' => '":name" works normally again.',
        ],
        'read_only_already' => [
            'on' => '":name" was in read-only mode already. Nothing was changed.',
            'off' => '":name" was not in read-only mode. Nothing was changed.',
        ],
        'already' => [
            'active' => '":name" is already active. Nothing was changed.',
            'suspended' => '":name" is already suspended. Nothing was changed.',
            'archived' => '":name" is already archived. Nothing was changed.',
        ],
        'done' => [
            'active' => '":name" is active again. Staff can sign in, and the messages that waited go out now.',
            'suspended' => '":name" is suspended. Staff are signed out and nothing is sent. Messages from customers are still received and kept in full for :days days; after that they are only counted.',
            'archived' => '":name" is archived. Its keys are revoked, its channels no longer answer, and it cannot be brought back.',
        ],
    ],

    'provisioning' => [
        // §8: the provisioning progress screen shows per-step status.
        'step' => [
            'tenant_record' => 'Creating workspace',
            'default_settings' => 'Applying default settings',
            'default_roles' => 'Setting up roles',
            'organization' => 'Setting up departments and queues',
            'sla_policy' => 'Applying service targets',
            'business_hours' => 'Setting business hours',
            'knowledge_base' => 'Preparing the knowledge base',
        ],
        'failed' => 'Setup could not finish at this step. Reference: :error_ref',
    ],

    'feature' => [
        // Registry #7 labels (FR-11) — what Doc 16's Backoffice shows next to each flag.
        'emergency_read_only' => 'Emergency read-only mode',
    ],
];
