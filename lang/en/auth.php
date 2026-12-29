<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Authentication copy (Doc 02 §8, §14; C-08, N-03)
|------------------------------------------------------------------------------
|
| Doc 02 §8: "Every error state has a designed i18n copy slot under the auth.*
| namespace." This file is that namespace's English half; lang/am mirrors it.
|
| THE MOST IMPORTANT LINE IN THIS FILE IS `failed.generic`, AND IT IS
| DELIBERATELY VAGUE. FR-02 and AC-01 require one identical message for every
| credential failure — wrong password, no such address, an address that exists
| in two workspaces. Any attempt to be more helpful here ("we don't recognise
| that email") reintroduces the enumeration oracle the whole login path is built
| to avoid. If someone asks for friendlier copy, the answer is the reset flow,
| not a more specific error.
|
| The two `failed.*` messages that ARE specific — disabled_user and
| suspended_tenant — are only reachable AFTER a correct password (FR-05), so
| they tell an attacker nothing they did not already prove.
|
*/

return [

    'failed' => [
        // FR-02 / AC-01: the one generic credential failure.
        'generic' => 'Those details don\'t match an account. Check them and try again.',

        // FR-03: a locked account gets the generic-shaped message with no
        // remaining time — "try again later", never "try again in 12 minutes",
        // which would tell an attacker exactly when to resume.
        'locked' => 'Too many attempts. Please try again later, or reset your password.',

        // FR-05, post-verification and non-technical.
        'disabled_user' => 'This account has been turned off. Contact your administrator.',
        'suspended_tenant' => 'This workspace is temporarily unavailable. Contact your administrator.',

        'ip_blocked' => 'Those details don\'t match an account. Check them and try again.',
        'bad_credentials' => 'Those details don\'t match an account. Check them and try again.',
        // Owner ruling R-2: recorded in events/audit as its own category, but the
        // PERSON always sees the generic text — a distinct message here would
        // confirm the address exists in more than one workspace (AC-01).
        'ambiguous_tenant' => 'Those details don\'t match an account. Check them and try again.',
        '2fa_failed' => 'That code didn\'t work. Check your authenticator and try again.',
    ],

    // §8's login card (step 13). `expired_notice` is FR-11's "session expired"
    // notice; `error_fallback` renders only when no problem-details detail
    // arrived (network failure, expired CSRF) — never in place of a server
    // refusal, whose own text always wins (AC-01: one rendering path).
    // The two `lang_*` endonyms are IDENTICAL in both language files by
    // design: a person hunting for their own language must find it written in
    // that language, whichever locale the card currently renders in.
    'login' => [
        'title' => 'Sign in',
        'email_label' => 'Email address',
        'password_label' => 'Password',
        'show_password' => 'Show',
        'hide_password' => 'Hide',
        'remember' => 'Keep me signed in',
        'submit' => 'Sign in',
        'submitting' => 'Signing in…',
        'forgot' => 'Forgot your password?',
        'expired_notice' => 'You were signed out after a period of inactivity. Sign in again to continue.',
        'error_fallback' => 'Something went wrong. Refresh the page and try again.',
        'language_label' => 'Language',
        'lang_english' => 'English',
        'lang_amharic' => 'አማርኛ',
        'continue' => 'Continue',
    ],

    'throttle' => [
        // SEC-05: shown when the per-IP limiter refuses before any hashing.
        'too_many_requests' => 'Too many attempts from this connection. Wait a moment and try again.',
    ],

    // FR-18/FR-19/FR-20: API tokens. The two refusal details are deliberately
    // uninformative (invalid never says WHY — see TokenRefused); the scope one
    // names the missing permission because AC-05 requires exactly that.
    'token' => [
        'invalid' => 'This request did not include a valid API token.',
        'expired' => 'This API token has expired. Create a new token or rotate it to continue.',
        'insufficient_scope' => 'This token does not include the :permission permission.',
    ],

    // FR-21/AC-06/EC-08: the widget session refusal. ONE detail for origin and
    // ancestor failures alike — see ErrorCode::OriginNotAllowed on why the
    // response never says which check refused.
    'widget' => [
        'origin_not_allowed' => 'This page is not on the widget\'s list of allowed sites. The site owner can update the list in widget settings.',
    ],

    // FR-23/FR-24/AC-07: the webhook refusal. ONE detail for every cause —
    // see ErrorCode::WebhookRejected; the audience is an integration log, not
    // a person, and it must not be a debugging oracle.
    'webhook' => [
        'rejected' => 'This webhook request could not be verified.',
    ],

    // FR-06/FR-07: 2FA enrolment, challenge and recovery (§8's wizard copy
    // slots; the full designed wizard arrives with the views step).
    '2fa' => [
        // Challenge-side errors. `voided` is FR-07's fifth failure — back to
        // the password; deliberately does not say how close to lockout the
        // account now is.
        'no_pending' => 'Sign in with your password first.',
        'one_proof_required' => 'Enter either your authenticator code or one recovery code.',
        'voided' => 'Too many incorrect codes. Sign in again from the start.',

        // EC-10's designed loser error — distinct from a wrong code, because
        // the fix is different: rescan, not retype.
        'enrolment_superseded' => 'A newer set-up was started in another tab. Scan the newest QR code and try again.',
        'already_enabled' => 'Two-factor authentication is already on. Turn it off first to set it up again.',

        // FR-08 admin reset.
        'user_not_found' => 'That user does not exist.',
        'confirm_name_mismatch' => 'The name you typed does not match this user. Nothing was changed.',
        'not_enabled_for_user' => 'This user does not have two-factor authentication turned on.',

        // Security-page section (§8/§9).
        'title' => 'Two-factor authentication',
        'status_on' => 'On',
        'status_off' => 'Off',
        'enable' => 'Set up two-factor authentication',
        'scan_instructions' => 'Scan this QR code with your authenticator app, or enter the secret manually.',
        'manual_secret' => 'Manual secret',
        'code_label' => 'Enter the 6-digit code from your app',
        'confirm_action' => 'Activate',
        'codes_warning' => 'Save these recovery codes now. They are shown only once, and each works only once.',
        'codes_saved' => 'I have saved these codes',
        'download_codes' => 'Download codes',
        'regenerate_codes' => 'Generate new recovery codes',
        'disable' => 'Turn off two-factor authentication',
        'disable_code_label' => 'Enter a current code to confirm',
        'low_codes_banner' => 'You have :count recovery codes left. Generate a new set soon.',

        // §8's enrolment wizard chrome (step 13). The gate copy is
        // `codes_saved` above — the checkbox half of the checkbox-OR-download
        // gate the codes step enforces.
        'wizard_scan_title' => 'Scan the QR code',
        'wizard_verify_title' => 'Enter the code from your app',
        'wizard_codes_title' => 'Save your recovery codes',
        'wizard_continue' => 'Continue',
        'wizard_done' => 'Done',
        'copy_secret' => 'Copy the secret',
        'copy_all_codes' => 'Copy all codes',
        'copied' => 'Copied',

        // The challenge step of the login card (step 13, §8). `recovery_used`
        // is FR-07's "shows remaining count" after a recovery sign-in.
        'challenge_title' => 'Enter your verification code',
        'challenge_intro' => 'Enter the 6-digit code from your authenticator app.',
        'use_recovery' => 'Use a recovery code instead',
        'use_totp' => 'Use your authenticator app instead',
        'recovery_label' => 'Recovery code',
        'recovery_submit' => 'Sign in with recovery code',
        'recovery_used' => 'You\'re signed in. That recovery code is now used up — you have :count left.',

        // EC-01's help sentence: a drifted phone clock is the actual cause when
        // a correct-looking code keeps failing. Wording is the frozen design's
        // (B7-S02-two-factor-challenge-v2), verbatim.
        'challenge_time_sync_help' => 'Codes keep failing? They are time-based. Check that your phone\'s clock is set automatically — more than about 30 seconds out and no code will match.',
    ],

    // Step 13: the session sentinel — §8's T-2 min warning toast and EC-02's
    // re-login modal. `relogin_intro` carries EC-02's promise in words: the
    // page state survives, because the modal never navigates.
    'session' => [
        'timeout_warning' => 'You\'ll be signed out in about two minutes unless you stay active.',
        'stay_signed_in' => 'Stay signed in',
        'relogin_title' => 'Sign in again to continue',
        'relogin_intro' => 'Your session has ended. Sign back in to pick up where you left off — your work on this page hasn\'t gone anywhere.',
    ],

    // FR-12's Security page (§8/§9). `location_unavailable` is FS-04's designed
    // degradation copy — a null city from GeoIP renders as this, never as an
    // error. `only_here` is §9's empty state, verbatim.
    'devices' => [
        'title' => 'Devices',
        'subtitle' => 'Everywhere you are signed in right now. Revoke anything you don\'t recognise.',
        'column_device' => 'Device',
        'column_first_seen' => 'First seen',
        'column_last_active' => 'Last active',
        'column_ip' => 'IP address',
        'column_location' => 'Location',
        'current_badge' => 'This device',
        'location_unavailable' => 'Location unavailable',
        'revoke' => 'Revoke',
        'revoke_confirm' => 'Confirm revoke',
        'revoke_others' => 'Revoke all other sessions',
        'revoke_others_title' => 'Revoke all other sessions?',
        'revoke_others_body' => 'Every session except this one will be signed out immediately, including open tabs on other devices.',
        'cancel' => 'Cancel',
        'only_here' => 'You\'re only signed in here.',
        'table_region_label' => 'Signed-in devices',
        'load_failed' => 'Your sessions could not be loaded. Refresh to try again.',
        'cannot_revoke_current' => 'This is your current session. Use sign out to end it.',
        'session_not_found' => 'That session no longer exists.',
    ],
    /*
    |--------------------------------------------------------------------------
    | Doc 02 §4.4 — password lifecycle (FR-15/FR-16/FR-17, SEC-01, EC-04)
    |--------------------------------------------------------------------------
    |
    | ENUMERATION RULES REACH INTO THE COPY: `forgot_sent` and
    | `invite_resent_note` are the uniform "if the account exists…" answers and
    | must never gain a variant that reveals whether anything matched (AC-01
    | compares response BYTES). `link_dead_body` is one message for every kind
    | of dead link — expired, used, superseded, never-existed — because
    | distinguishing them confirms the link was once real (SEC-01). And per
    | ruling R-7, nothing here may ever explain the multi-tenant escape hatch;
    | that lives in runbook copy only.
    |
    | `forgot_sent` also carries FS-02's "UI notes possible delay" clause.
    */
    'password' => [
        'policy_failed' => 'That password doesn\'t meet the requirements.',
        'rule_length' => 'Use at least :min characters.',
        'rule_classes' => 'Mix at least three of: lowercase letters, capital letters, numbers, symbols.',
        'rule_breached' => 'That password has appeared in a known data breach. Please choose a different one.',
        'rule_reuse' => 'You\'ve used that password recently. Choose one you haven\'t used before.',
        'confirm_mismatch' => 'The two passwords don\'t match.',
        'current_password_wrong' => 'Your current password didn\'t match.',

        'forgot_title' => 'Reset your password',
        'forgot_intro' => 'Enter your work email and we\'ll send you a link to choose a new password.',
        'email_label' => 'Email address',
        'forgot_submit' => 'Send reset link',
        'forgot_sent' => 'If that address has an account, a reset link is on its way. It can take a minute or two to arrive.',

        'reset_title' => 'Choose a new password',
        'password_label' => 'New password',
        'confirm_label' => 'Repeat the new password',
        'reset_submit' => 'Change password',
        'reset_done' => 'Your password has been changed. Sign in with the new one — everywhere else has been signed out.',

        'link_dead_title' => 'This link can\'t be used',
        'link_dead_body' => 'It may have expired or already been used.',
        'link_dead_again' => 'Request a new link',

        'invite_title' => 'Set your password',
        'invite_intro' => 'Your account is ready. Choose a password to start using it.',
        'invite_submit' => 'Set password and continue',
        'invite_done' => 'Your password is set. You can sign in now.',
        'invite_resend' => 'Send me a new invitation link',
        'invite_resent_note' => 'If that address was invited, a new link is on its way. It can take a minute or two to arrive.',

        'expired_notice' => 'Your password has expired. Choose a new one to continue.',

        // Step 13: §9's strength meter (text, never color alone — §13) and
        // §8's invitation profile completion.
        'strength_label' => 'Password strength: :level',
        'strength_weak' => 'too short',
        'strength_fair' => 'okay',
        'strength_strong' => 'strong',
        'name_label' => 'Your name',
        'invalid_language' => 'Choose one of the available languages.',
        'invalid_name' => 'That name is too long.',

        'change_title' => 'Change password',
        'current_password_label' => 'Current password',
        'change_submit' => 'Change password',
        'changed_ok' => 'Your password has been changed. Other sessions have been signed out.',
    ],

    // Repair "sign-in" items 5 and 7 (Doc 02 FR-13, Doc 07 SEC-03): the account
    // links every staff screen carries, and the bar an ended session shows.
    'account' => [
        'label' => 'Your account',
        'security' => 'Security',
        'sign_out' => 'Sign out',
        'sign_out_failed' => 'Sign-out did not work. Check your connection and try again.',
        'unsent_warning' => 'Replies not sent yet: :count. If you sign out now, they are deleted.',
        'stay_signed_in' => 'Stay signed in',
        'sign_out_anyway' => 'Sign out and delete them',
        'signed_out' => 'You are signed out.',
        'sign_in_again' => 'Sign in again.',
        'signed_out_hint' => 'Sign-in opens in a new tab. What you typed stays here.',
    ],

    // FR-16/FR-17 email copy (§14). :workspace is the operator's name — data,
    // never copy (N-03). `link_fallback` prefixes the raw URL for clients that
    // don't render the button.
    'mail' => [
        'reset_subject' => 'Reset your :workspace password',
        'reset_line1' => 'Someone asked to reset the password for your :workspace account.',
        'reset_action' => 'Choose a new password',
        'reset_valid' => 'This link works once and expires in :minutes minutes.',
        'reset_ignore' => 'If this wasn\'t you, you can ignore this email — your password is unchanged.',
        'invite_subject' => 'You\'ve been invited to :workspace',
        'invite_line1' => 'An administrator created an account for you on :workspace.',
        'invite_action' => 'Set your password',
        'invite_valid' => 'This link works once and expires in :days days.',
        'invite_ignore' => 'If you weren\'t expecting this, you can ignore this email.',
        'link_fallback' => 'If the button doesn\'t work, copy this address into your browser:',
    ],

];
