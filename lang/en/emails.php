<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Doc 16 T-02, B7-S09: the emails the platform sends. Everything around the words comes from the look of the company — English
|------------------------------------------------------------------------------
*/

return [
    'name' => [
        'reset' => 'Password reset',
        'invitation' => 'Invitation',
        'new_device' => 'New device signed in',
        'staff_notice' => 'Notice to your team',
        'workspace_alert' => 'Alert to admins',
        'scheduled_report' => 'Scheduled report',
        'ticket_resolved' => 'Ticket resolved and rating',
        'transcript' => 'Copy of a chat',
    ],
    'subject' => [
        'reset' => 'Reset your :product password',
        'invitation' => 'You have been invited to :product',
        'new_device' => 'New sign-in to :product from a device we do not recognize',
        'staff_notice' => ':title',
        'workspace_alert' => ':product needs your attention: :title',
        'scheduled_report' => ':report, :period',
        'ticket_resolved' => 'Your request :ticket is solved',
        'transcript' => 'Your chat with :product',
    ],
    'title' => [
        'reset' => 'Reset your password',
        'invitation' => 'Welcome to :product',
        'new_device' => 'New sign-in from a device we do not recognize',
        'staff_notice' => ':title',
        'workspace_alert' => ':title',
        'scheduled_report' => ':report',
        'ticket_resolved' => 'Your request is solved',
        'transcript' => 'A copy of your chat',
    ],
    'body' => [
        'reset' => [
            'lead' => 'A password reset was requested for this email address. If that was you, choose a new password now.',
            'valid' => 'The link works once, for :minutes minutes. Setting a new password signs you out on every other device.',
            'ignore' => 'If you did not ask for this, ignore this email. Nothing has changed and no password has been reset.',
        ],
        'invitation' => [
            'lead' => 'An administrator created an account for you on :product. Set a password and you can start straight away.',
            'valid' => 'This link works once, for :days days. Nobody chooses or sees your password: you set it yourself on the next screen.',
            'ignore' => 'Not expecting this? You can ignore it, and tell your IT contact.',
        ],
        'new_device' => [
            'lead' => 'Someone signed in to :product on a device we have not seen before. If that was you, there is nothing to do.',
            'not_you' => 'If it was not you, change your password now and tell your supervisor.',
            'manage' => 'You can see and sign out every device you use in your account, under Security.',
        ],
        'staff_notice' => [
            'lead' => ':text',
            'why' => 'You get this because of your notification settings. You can change them in your account.',
        ],
        'workspace_alert' => [
            'lead' => ':text',
            'why' => 'You get this because you look after :product.',
        ],
        'scheduled_report' => [
            'lead' => 'The report “:report” for :period is ready.',
            'valid' => 'Only people who may see this report can open the link.',
        ],
        'ticket_resolved' => [
            'lead' => 'Your request :ticket is solved. If something is still open, write to us again.',
            'rate' => 'How did we do? One press tells us.',
        ],
        'transcript' => [
            'lead' => 'Here is the chat you asked for.',
            'ignore' => 'If you did not ask for this, somebody typed your address by mistake. You can ignore it.',
        ],
    ],
    'action' => [
        'reset' => 'Choose a new password',
        'invitation' => 'Set your password',
        'new_device' => 'Change my password',
        'staff_notice' => 'Open it',
        'workspace_alert' => 'Look at it',
        'scheduled_report' => 'Open the report',
        'ticket_resolved' => 'Rate our help',
    ],
    'fact' => [
        'device' => 'Device',
        'place' => 'Where',
        'time' => 'When',
        'ip' => 'IP address',
    ],
    'link_fallback' => 'Or paste this into your browser:',
    'sample' => [
        'title' => 'A ticket was assigned to you',
        'text' => '#4812, Withdrawal not received, is yours now.',
        'report' => 'Weekly summary',
        'period' => '28 December to 3 January',
        'device' => 'Chrome on Windows',
        'place' => 'Addis Ababa, Ethiopia',
        'time' => '3 January, 07:04',
        'said_customer' => 'I tried to withdraw 2,500 birr and it has not arrived.',
        'said_team' => 'Thank you. I can see the request, let me check it now.',
    ],
];
