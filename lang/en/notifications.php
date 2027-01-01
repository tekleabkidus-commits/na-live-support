<?php

declare(strict_types=1);

/* Who hears about what, and how (Doc 16 FR-09, B6-S12), and every notice in words: ids become sentences here, and nothing a customer wrote is ever in one. */
return [
    'title' => 'Notifications',
    'lead_mine' => 'Mine: :name. What reaches you, where, and who decided it.',
    'lead_roles' => 'What a role gets unless a person chose for themselves.',
    'tab' => [
        'nav' => 'Pages about notifications',
        'mine' => 'Mine',
        'roles' => 'Role defaults',
    ],
    'channel' => [
        'in_app' => 'In the app',
        'email' => 'Email',
        'sms' => 'SMS',
    ],
    'table' => [
        'what' => 'What happens',
        'caption' => 'Your notifications, one row for each kind and one column for each way',
        'why' => 'Why?',
        'why_of' => 'Why: :what',
        'empty' => 'Nothing to choose here yet',
        'empty_body' => 'When a part of the system has something to tell you, it appears here by itself.',
        'hidden' => ':count more kinds go only to people who manage those parts.',
        'loading' => 'Reading your notifications',
    ],
    'key' => [
        'title' => 'Key',
        'own_on' => 'On, your choice',
        'own_off' => 'Off, your choice',
        'follows' => 'Follows your role',
        'standard' => 'Follows the standard',
        'locked' => 'Cannot be muted',
        'closed' => 'Cannot reach you this way',
    ],
    'cell' => [
        'own_on' => 'On',
        'own_off' => 'Off',
        'role_on' => 'Role: on',
        'role_off' => 'Role: off',
        'platform_on' => 'Standard: on',
        'platform_off' => 'Standard: off',
        'locked' => 'On, locked',
        'locked_closed' => 'Locked, but closed',
        'instead' => 'On, instead',
        'closed' => 'Not available',
    ],
    'press' => [
        'on' => 'Turn on',
        'off' => 'Turn off',
        'label' => ':what, :channel: :state. Press to change.',
        'fixed' => ':what, :channel: :state.',
        'back' => 'Follow my role again',
    ],
    'why' => [
        'platform' => 'Standard of the platform',
        'role' => 'Default of your role',
        'own' => 'Your setting',
        'result' => 'What happens',
        'on' => 'On',
        'off' => 'Off',
        'not_set' => 'Not set',
        'follows' => 'Follows the default',
    ],
    'result' => [
        'own_on' => ':channel: you get it, your choice.',
        'own_off' => ':channel: nothing, your choice wins.',
        'default_on' => ':channel: you get it.',
        'default_off' => ':channel: nothing.',
        'closed' => ':channel: cannot reach you yet.',
        'mandate' => ':channel: you get it, and it cannot be muted.',
        'mandate_closed' => ':channel: locked on, but it cannot reach you. Another way is used.',
        'instead' => ':channel: you get it here instead, because the locked way cannot reach you.',
    ],
    'lock' => [
        'title' => 'Why this cannot be muted',
        'by' => ':person, :time',
        'somebody' => 'An admin',
        'keeps' => 'It keeps :channel on. The other ways are yours to choose.',
        'instead' => ':channel cannot reach you, so it goes to :other instead. Locked means it cannot be muted. It does not mean it must be :channel.',
    ],
    'mute' => [
        'title' => 'Quick mute',
        'body' => 'Email and SMS stop. The bell keeps every notice for you.',
        'keep' => '{1} One locked kind still comes through.|[2,*] :count locked kinds still come through.',
        'two_hours' => 'Mute for 2 hours',
        'today' => 'Mute for today',
        'until' => 'Muted until :time',
        'end' => 'End now',
    ],
    'zone' => [
        'label' => 'Your time zone',
        'body' => '"For today" ends at midnight there.',
        'company' => 'Same as the company',
    ],
    'phone' => [
        'title' => 'SMS to your phone',
        'none' => 'To get SMS, give your number and agree. You do not have to.',
        'has' => 'SMS goes to :phone.',
        'label' => 'Phone number with country code',
        'consent' => 'I agree to get SMS about my work at this number. I can take this back at any time.',
        'save' => 'Save number',
        'change' => 'Change number',
        'remove' => 'Remove number',
        'says' => 'The SMS only says that something waits in the app. It names no ticket and no customer.',
    ],
    'sms' => [
        'module' => 'SMS to the team is not switched on in your company. An admin can do that under SMS.',
        'gateway' => 'Your company has no SMS connection yet, so no SMS can go out.',
        'phone' => 'SMS is closed until you give a phone number and agree. You do not have to.',
        'consent' => 'SMS is closed until you agree to it.',
    ],
    'save' => [
        'saved' => 'Saved',
        'failed' => ':what, :channel was not saved and is back to: :state',
        'others' => 'Everything else is saved.',
        'again' => 'Try again',
    ],
    'narrow' => [
        'title' => 'To change these you need a larger screen',
        'body' => 'You can read everything here. The quick mute works anywhere.',
    ],
    'refused' => [
        'mandated' => 'This cannot be muted. The page says who decided that and why.',
        'closed' => 'SMS cannot reach you yet. Give your number and agree first.',
        'phone' => 'This is no phone number with a country code. Example: +251 911 234 567',
        'consent' => 'Without your consent no SMS is sent, so the number is not saved.',
        'reason' => 'Say why. Everybody who meets the lock can read it.',
    ],
    'roles' => [
        'pick' => 'Role',
        'people' => '{0} nobody has it|{1} one person|[2,*] :count people',
        'caption' => 'Defaults of the role :role',
        'lead' => 'This is the middle layer. It decides what people with this role get unless they chose for themselves.',
        'standard' => 'Standard: :state',
        'set_on' => 'On for this role',
        'set_off' => 'Off for this role',
        'locked' => 'Locked on',
        'choose' => ':what, :channel',
        'option_standard' => 'Standard (:state)',
        'option_on' => 'On',
        'option_off' => 'Off',
        'ask_title' => ':what, :channel: :state',
        'reaches' => '{0} This changes what nobody receives.|{1} This changes what one person receives.|[2,*] This changes what :count people receive.',
        'chose' => '{1} One person chose for themselves here. Their setting stays: a default never goes over a person\'s own choice.|[2,*] :count people chose for themselves here. Their setting stays: a default never goes over a person\'s own choice.',
        'save' => '{0} Save|{1} Save for one person|[2,*] Save for :count people',
        'cancel' => 'Cancel',
        'lock' => 'Lock',
        'unlock' => 'Unlock',
        'lock_label' => 'Lock :what, :channel so that nobody with this role can mute it',
        'unlock_label' => 'Unlock :what, :channel',
        'lock_title' => 'Nobody with the role :role can mute this any more',
        'lock_body' => ':what always arrives: :channel. If that cannot reach somebody, the next way is used. Everybody it concerns can read your name and your reason.',
        'lock_reason' => 'Why',
        'lock_hint' => 'One sentence that a colleague understands',
        'lock_yes' => 'Lock it on',
        'unlock_title' => 'Unlock this for the role :role?',
        'unlock_body' => 'Everybody with this role decides for themselves again.',
        'waits' => 'A second person has to agree first. Until then nothing changes.',
        'pending_on' => 'lock :channel on',
        'pending_off' => 'unlock :channel',
        'read_only' => 'You can read this page. Changing it needs the right to edit settings.',
        'sms_note' => 'SMS reaches only people who gave a number and agreed.',
    ],
    'file_until' => 'The file is kept until :day.',
    'family' => [
        'assignment' => 'A ticket comes to me',
        'mention' => 'Someone mentions me in a note',
        'follower' => 'A ticket I follow changes',
        'escalation' => 'A ticket is escalated to me',
        'sla' => 'A reply time is about to be missed',
        'window_closing' => 'A reply window is closing',
        'reply_failed' => 'My reply did not go out',
        'bulk' => 'A big job of mine is finished',
        'broadcast' => 'A supervisor writes to the queue',
        'automation' => 'An automatic rule tells me something',
        'knowledge' => 'An article needs me',
        'report' => 'A report is ready',
        'queues' => 'A queue or a ticket is stuck',
        'channel' => 'A channel goes down',
        'gateway' => 'The SMS connection has a problem',
        'ai' => 'The AI does something unusual',
        'workspace' => 'The company\'s settings need somebody',
        'security' => 'Something about the safety of my account',
    ],
    'category' => [
        'inbox_reopened' => 'A ticket of mine was opened again',
        'inbox_pulled_in' => 'I was added to a queue for a while',
        'sms_broadcast_finished' => 'My SMS broadcast is finished',
        'automation_problem' => 'An automatic rule was stopped',
        'workspace_quota' => 'A limit of the plan is nearly used',
        'workspace_sender' => 'A sender address lost its proof',
        'workspace_email_plain' => 'An email lost its look',
        'workspace_approval' => 'A change waits for a second person',
    ],
    'purpose' => [
        'auth' => 'sign-in mail',
        'notifications' => 'notices',
        'reports' => 'reports',
    ],
    'say' => [
        'other' => 'Something waits for you',
        'inbox_assignment' => [
            'title' => ':ticket was assigned to you',
            'text' => 'Open it to read the conversation.',
        ],
        'inbox_reopened' => [
            'title' => ':ticket was opened again',
            'text' => 'The customer wrote again on a ticket of yours.',
        ],
        'inbox_pulled_in' => [
            'title' => 'You were added to the queue :queue',
            'text' => 'For a while you get tickets from it too.',
        ],
        'inbox_mention' => [
            'title' => 'Somebody mentioned you in a note on :ticket',
            'text' => 'Only colleagues can read that note.',
        ],
        'inbox_follower' => [
            'title' => ':ticket, which you follow, has news',
        ],
        'inbox_follower_status' => [
            'title' => ':ticket, which you follow, has a new status',
        ],
        'inbox_follower_reply' => [
            'title' => ':ticket, which you follow, got a reply',
        ],
        'inbox_follower_escalation' => [
            'title' => ':ticket, which you follow, was escalated',
        ],
        'inbox_follower_added' => [
            'title' => 'You now follow :ticket',
            'text' => 'A colleague added you. You hear about its changes.',
        ],
        'inbox_escalation' => [
            'title' => ':ticket was escalated to you',
            'text' => 'The note on it says why.',
        ],
        'inbox_escalation_back' => [
            'title' => ':ticket is back with you',
            'text' => 'It is not escalated any more.',
        ],
        'inbox_escalation_rerouted' => [
            'title' => ':ticket: the person you escalated to is gone',
            'text' => 'It is with the supervisors now.',
        ],
        'inbox_sla_warning' => [
            'title' => 'The reply time of :ticket needs attention',
        ],
        'inbox_sla_warning_soon' => [
            'title' => 'The reply time of :ticket is about to be missed',
            'text' => 'There is still time to answer.',
        ],
        'inbox_sla_warning_missed' => [
            'title' => 'The reply time of :ticket was missed',
            'text' => 'The customer waits longer than promised.',
        ],
        'inbox_window_closing' => [
            'title' => 'The reply window of :ticket is closing',
            'text' => 'After that, Telegram takes no message until the customer writes.',
        ],
        'telegram_window_closing' => [
            'title' => 'The reply window of :ticket is closing',
            'text' => 'After that, Telegram takes no message until the customer writes.',
        ],
        'inbox_bulk_completed' => [
            'title' => 'Your bulk update is finished: :ok done, :failed not',
        ],
        'inbox_reply_failed' => [
            'title' => 'Your reply on :ticket did not go out',
            'text' => 'Open it to see why and to send it again.',
        ],
        'sms_broadcast_finished' => [
            'title' => 'Your SMS broadcast is finished: :ok sent, :failed failed',
        ],
        'sms_broadcast_finished_stopped' => [
            'title' => 'Your SMS broadcast was stopped: :ok were already sent',
        ],
        'sms_gateway_health' => [
            'title' => 'The SMS connection :gateway changed',
        ],
        'sms_gateway_health_down' => [
            'title' => 'The SMS connection :gateway is down',
            'text' => 'SMS goes out over another connection, if there is one.',
        ],
        'sms_gateway_health_degraded' => [
            'title' => 'The SMS connection :gateway has problems',
            'text' => 'Some SMS may arrive late or not at all.',
        ],
        'sms_gateway_health_healthy' => [
            'title' => 'The SMS connection :gateway works again',
        ],
        'sms_cost_threshold' => [
            'title' => 'SMS costs this month passed your mark',
            'text' => ':spend :currency spent, your mark is :threshold :currency.',
        ],
        'telegram_connection_state' => [
            'title' => 'The Telegram account :account changed',
            'text' => 'Open the bots page to see whether replies go out.',
        ],
        'telegram_connection_pending' => [
            'title' => 'The Telegram account :account waits for confirmation',
            'text' => 'Until somebody accepts it, its messages do not arrive.',
        ],
        'telegram_connection_flap_digest' => [
            'title' => 'The Telegram account :account keeps switching on and off',
        ],
        'telegram_misconfigured_source' => [
            'title' => 'The bot :bot gets messages it is not set up for',
            'text' => 'They are kept. Change the way the bot works, or disconnect the account.',
        ],
        'telegram_webhook_silent' => [
            'title' => 'The bot :bot is silent',
            'text' => 'Telegram holds messages for it and none arrive. Connect it again on the bots page.',
        ],
        'ai_killswitch_changed' => [
            'title' => 'A stop switch of the AI was moved',
            'text' => 'The page with the stops shows what works now.',
        ],
        'ai_quota_80' => [
            'title' => 'The AI has used :percent% of today\'s limit',
            'text' => 'When it is used up, the AI stops until tomorrow.',
        ],
        'ai_quota_80_full' => [
            'title' => 'The AI\'s limit for today is used up',
            'text' => 'It starts again tomorrow. Colleagues can still answer.',
        ],
        'ai_anomaly' => [
            'title' => 'The AI noticed something unusual',
            'text' => 'Compare it with what you see in the inbox.',
        ],
        'ai_digest' => [
            'title' => 'Your daily summary is ready',
        ],
        'kb_review_requested' => [
            'title' => 'An article waits for your review',
        ],
        'kb_changes_requested' => [
            'title' => 'Your article needs changes',
            'text' => 'The reviewer left a comment.',
        ],
        'kb_lock_taken_over' => [
            'title' => 'A colleague took over the article you were editing',
            'text' => 'What you saved is kept.',
        ],
        'routing_broadcast' => [
            'title' => ':person to the queue :queue',
            'text' => ':note',
        ],
        'routing_no_skill_match' => [
            'title' => ':count tickets in :queue find nobody who can take them',
            'text' => 'Nobody with the needed language is online.',
        ],
        'routing_rescue_flagged' => [
            'title' => ':ticket is stuck',
            'text' => 'It needs somebody to look at it.',
        ],
        'routing_rescue_flagged_heartbeat_lost' => [
            'title' => ':ticket is with somebody who went away',
            'text' => 'The customer waits. Give it to somebody else.',
        ],
        'routing_rescue_flagged_channel_unreachable' => [
            'title' => ':ticket: the customer cannot be reached',
            'text' => 'The channel takes no message now.',
        ],
        'routing_rescue_flagged_returned' => [
            'title' => ':ticket went back to its queue',
            'text' => 'The person who had it was away too long.',
        ],
        'routing_pull_in_recurring' => [
            'title' => ':person was added to :queue again and again this week',
            'text' => 'Perhaps they should be a member of it.',
        ],
        'automation_rule' => [
            'title' => 'The rule :rule tells you something about :ticket',
        ],
        'automation_problem' => [
            'title' => 'An automatic rule needs attention',
        ],
        'automation_problem_guard' => [
            'title' => 'The rule :rule was stopped, because it kept starting itself',
            'text' => 'Look at what starts it.',
        ],
        'automation_problem_webhook' => [
            'title' => 'An address that the rule :rule calls does not answer',
            'text' => 'After eight tries it was switched off. Check the address and switch it on again.',
        ],
        'workspace_quota' => [
            'title' => ':quota: :percent% used',
            'text' => 'The page shows how much is left.',
        ],
        'workspace_quota_full' => [
            'title' => ':quota: used up',
            'text' => 'What goes over it is refused until there is room again.',
        ],
        'workspace_sender' => [
            'title' => ':domain lost its proof, so mail goes out from the platform\'s address',
            'text' => 'Every mail still arrives. The page shows which record is missing.',
        ],
        'workspace_email_plain' => [
            'title' => '“:email” goes out without its look',
            'text' => 'The words still arrive. Put it back to an earlier version until the look is repaired.',
        ],
        // Doc 15 FR-16/FR-17: a link and never a number (P15-19).
        'reports_export_ready' => [
            'title' => 'Your file “:report” is ready',
            'text' => 'It opens after you sign in. :until',
        ],
        'reports_export_failed' => [
            'title' => 'Your file “:report” could not be made',
            'text' => 'Open it to see why.',
        ],
        'reports_delivered' => [
            'title' => 'Report ready: :report',
            'text' => 'The link opens after you sign in. This message holds no numbers on purpose. :until',
        ],
        'reports_schedule_stopped_paused' => [
            'title' => 'The report schedule “:report” was paused',
            'text' => 'Nothing is sent until somebody looks at it. Open it to see why.',
        ],
        'reports_schedule_stopped_failed' => [
            'title' => 'The scheduled report “:report” could not be sent',
            'text' => 'Open the schedule to see why.',
        ],
        'reports_schedule_stopped_missed' => [
            'title' => 'The scheduled report “:report” was not sent on time',
            'text' => 'Open the schedule to see why.',
        ],
        'reports_schedule_stopped' => [
            'title' => 'The report schedule “:report” needs somebody',
            'text' => 'Open it to see why.',
        ],
        'workspace_approval' => [
            'title' => 'A change waits for a second person',
            'text' => ':person asked for it. You may agree or say no.',
        ],
        'customers_merge_completed' => [
            'title' => 'Two customers are one now',
        ],
        'customers_export_ready' => [
            'title' => 'Your customer export is ready',
        ],
        'security_staff_sms' => [
            'title' => 'Something changed on your account',
            'text' => 'If it was not you, change your password now.',
        ],
    ],
];
