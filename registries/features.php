<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Feature-flag registry — registry #7 (CLAUDE.md §2, Doc 01 FR-11, ADR 0005)
|------------------------------------------------------------------------------
|
| Every module registers its feature-flag keys here so Doc 16's Backoffice can
| enumerate and toggle them without code knowledge (FR-11). No flag may be read
| or written unless registered — FeatureRegistry throws on an unknown key, the
| same posture as the settings engine.
|
| Entry schema (all fields required):
|   key               string  dot-namespaced, e.g. "widget.file_upload"
|   label_i18n_key    string  what Doc 16 shows an operator (N-03: never raw text)
|   default           bool    the value every tenant starts with
|   tenant_toggleable bool    false = platform-only switch, invisible to operators
|   owning_doc        string  "DocNN"
|
| Doc 16 FR-11/FR-12 (T-06) adds what the switch board needs. All optional, checked by
| registry-check when present; an entry without them still appears on the board:
|   kind              string  "module" (a card), "part" (a chip on its module's card) or
|                             "stop" (true means stopped; shown on the stop page)
|   module            string  the card a part or a stop belongs to
|   order             int     place of the card on the board
|   requires          list    module keys that must be on (the dependency lines)
|   channel           string  the adapter channel whose conversations live in this module
|   customer_channel  bool    customers write in through it (EC-10's last-channel warning)
|   routes            list    route-name patterns that answer `feature_disabled` while off
|   parks             list    durable consumers and routers whose work waits while the module is off (or
|                             the stop is on) and run, in order, when it comes back (EC-06)
|
| N-19 (flags hide, they never destroy): registered keys must never appear in a
| migration — a flag may guard rendering and routing, never schema or deletes.
| tests/Feature/Foundation/FeatureRegistryTest.php greps for exactly that.
|
*/

return [
    [
        // FS-03's runbook switch: "enable emergency read-only mode flag while
        // diagnosing" an isolation failure. Platform-only by nature — an operator
        // must not be able to lift the platform out of a safety mode. Its position is
        // on the company's row (EmergencyReadOnly, ADR 0089); `tenant:read-only` moves it.
        'key' => 'platform.emergency_read_only',
        'label_i18n_key' => 'foundation.feature.emergency_read_only',
        'default' => false,
        'tenant_toggleable' => false,
        'owning_doc' => 'Doc01',
    ],
    [
        // Doc 07 FR-18: "voice recording behind flag". The flag gates the
        // composer affordance's RENDERING only (N-19 — flags hide, never
        // destroy); the recording rides the existing Doc 04 attachment chain
        // when on. Default OFF; tenant-toggleable so an operator can opt in.
        'key' => 'inbox.voice_recording',
        'label_i18n_key' => 'inbox.feature.voice_recording',
        'default' => false,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc07',
        'kind' => 'part',
        'module' => 'voice.enabled',
    ],
    [
        // Doc 12 R-04: the tenant-wide "pause all rules" switch — instant, an
        // evaluation short-circuit only (N-19: it hides behavior, destroys
        // nothing; armed SLA instances and logs are untouched). Lives in the
        // incident runbook beside Doc 09's AI kill switches. default false =
        // rules RUN; true = paused.
        'key' => 'automation.rules_pause',
        'label_i18n_key' => 'workflow.feature.rules_pause',
        'default' => false,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc12',
        'kind' => 'stop',
        'module' => 'automation.enabled',
        // B6-S16 P04: what would have started a rule waits and runs in order after the pause.
        'parks' => [App\Jobs\Automation\AutomationEventConsumer::class],
    ],
    [
        // Doc 13 FR-16: "voice recording behind the platform flag (default off per the
        // series stance)". PLATFORM-scoped (tenant_toggleable false — the
        // emergency_read_only idiom): the webchat adapter's media list and the
        // composer's attach row read it; N-19 — hides, never destroys. Doc 07's
        // inbox.voice_recording is the STAFF composer's own flag and stays.
        'key' => 'widget.voice_recording',
        'label_i18n_key' => 'widget.feature.voice_recording',
        'default' => false,
        'tenant_toggleable' => false,
        'owning_doc' => 'Doc13',
        'kind' => 'part',
        'module' => 'voice.enabled',
    ],
    [
        // Doc 14 (S14 step 2b) / Doc 16 FR-11's `flag.sms`: the module switch. OFF → every send is
        // skipped with reason feature_disabled (A-67 pre-guard; N-19: hides, never destroys — no
        // migration, no delete reads it). Doc 16 renders the card; Doc 14 registers it.
        'key' => 'sms.enabled',
        'label_i18n_key' => 'sms.feature.enabled',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc14',
        'kind' => 'module',
        'order' => 30,
        // The delivery reports of messages already sent keep coming in: work in flight completes (FR-12).
        'routes' => ['sms.*', 'inbox.sms.*'],
    ],

    /*
    | Doc 16 FR-11: the other twelve modules. Every one starts ON, because every one of them
    | is running today; switching one off is always a person's own act.
    */
    [
        // Off: Telegram's updates are acknowledged and wait (Doc 05's suspension contract), replies
        // are refused at the composer, the bot screens are gone. Nothing is taken off Telegram.
        'key' => 'telegram.enabled',
        'label_i18n_key' => 'flags.module.telegram.name',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc05',
        'kind' => 'module',
        'order' => 10,
        'channel' => 'telegram',
        'customer_channel' => true,
        'routes' => ['telegram.*'],
        'parks' => [App\Jobs\Telegram\RouteTelegramUpdate::class],
    ],
    [
        // Off: the shim is an empty answer, so the operator's site shows no launcher and no error.
        'key' => 'livechat.enabled',
        'label_i18n_key' => 'flags.module.livechat.name',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc13',
        'kind' => 'module',
        'order' => 20,
        'channel' => 'webchat',
        'customer_channel' => true,
        'routes' => ['widgets.*', 'widget.*', 'auth.widget.session', 'kb.widget.*', 'csat.widget.submit'],
    ],
    [
        // Off: the enablement port says no, so a new chat goes straight to the queue (Doc 09 FR-18).
        // The stop page's own AI switches keep their route: a stop must never hide the stops.
        'key' => 'ai_chatbot.enabled',
        'label_i18n_key' => 'flags.module.ai_chatbot.name',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc09',
        'kind' => 'module',
        'order' => 40,
        'requires' => ['kb.enabled'],
        'routes' => ['ai.backoffice.persona*', 'ai.backoffice.thresholds*'],
    ],
    [
        'key' => 'ai_copilot.enabled',
        'label_i18n_key' => 'flags.module.ai_copilot.name',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc09',
        'kind' => 'module',
        'order' => 50,
        'requires' => ['kb.enabled'],
        'routes' => ['inbox.ai.copilot.*'],
    ],
    [
        // Off: articles published meanwhile are indexed when the module comes back.
        'key' => 'kb.enabled',
        'label_i18n_key' => 'flags.module.kb.name',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc10',
        'kind' => 'module',
        'order' => 60,
        'routes' => ['kb.*'],
        'parks' => [App\Jobs\Kb\KbIndexMaintenanceConsumer::class, App\Jobs\Kb\KbTranslationStateConsumer::class, App\Jobs\Kb\KbSearchIndexer::class],
    ],
    [
        // Off: a voice message a customer sends is acknowledged and waits whole, and arrives in the
        // inbox when the module comes back (B6-S13 L07). Both recording buttons go.
        'key' => 'voice.enabled',
        'label_i18n_key' => 'flags.module.voice.name',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc04',
        'kind' => 'module',
        'order' => 70,
        'parks' => [App\Jobs\Telegram\RouteTelegramUpdate::class, App\Jobs\Ai\TranscribeVoiceConsumer::class],
    ],
    [
        // Off: nobody can attach a file here; what was added before can be taken out. A photo a customer sends in Telegram still arrives:
        // refusing it would lose what the customer said.
        'key' => 'uploads.enabled',
        'label_i18n_key' => 'flags.module.uploads.name',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc04',
        'kind' => 'module',
        'order' => 80,
        'routes' => ['widget.media.store', 'kb.media.store', 'inbox.composer.files.store'],
    ],
    [
        'key' => 'translation.enabled',
        'label_i18n_key' => 'flags.module.translation.name',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc09',
        'kind' => 'module',
        'order' => 90,
        'routes' => ['kb.articles.translate_all'],
    ],
    [
        'key' => 'reports.enabled',
        'label_i18n_key' => 'flags.module.reports.name',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc15',
        'kind' => 'module',
        'order' => 100,
        'routes' => ['reports.*'],
    ],
    [
        // Off: a ticket closed meanwhile asks its question when the module comes back, if the
        // question still makes sense by then (the survey window decides, Doc 12).
        'key' => 'surveys.enabled',
        'label_i18n_key' => 'flags.module.surveys.name',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc12',
        'kind' => 'module',
        'order' => 110,
        'routes' => ['workflow.csat*'],
        'parks' => [App\Jobs\Csat\CsatArmConsumer::class],
    ],
    [
        'key' => 'sla.enabled',
        'label_i18n_key' => 'flags.module.sla.name',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc12',
        'kind' => 'module',
        'order' => 120,
        'routes' => ['workflow.sla*'],
        'parks' => [App\Jobs\Sla\SlaLifecycleConsumer::class],
    ],
    [
        'key' => 'automation.enabled',
        'label_i18n_key' => 'flags.module.automation.name',
        'default' => true,
        'tenant_toggleable' => true,
        'owning_doc' => 'Doc12',
        'kind' => 'module',
        'order' => 130,
        'routes' => ['workflow.rules*', 'workflow.keyword_sets*', 'workflow.destinations*'],
        'parks' => [App\Jobs\Automation\AutomationEventConsumer::class],
    ],
];
