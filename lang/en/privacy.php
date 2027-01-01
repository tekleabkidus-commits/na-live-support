<?php

declare(strict_types=1);

/*
| Doc 17 sections 4.5 and 8: a customer's data, taken out or erased.
*/

return [
    'shell' => [
        'title' => 'Privacy requests', 'subtitle' => 'A customer\'s data: a copy for them, or its erasure.', 'sections' => 'Privacy sections',
        'tab_erasures' => 'Erasures', 'tab_exports' => 'Data packages',
        'small_screen' => 'An erasure is a big step. You can read it here, but decide on it from tablet size up.',
    ],
    'common' => ['customer' => 'Customer', 'none_yet' => 'Nothing yet', 'back' => 'Back to all requests', 'unknown' => 'No name', 'offline' => 'This could not be sent. Try again.'],

    'source' => ['customer_request' => 'The customer asked', 'regulator' => 'A regulator asked', 'operator_policy' => 'Company policy'],
    'scope' => ['full' => 'The whole customer', 'conversations' => 'Some conversations only', 'record_only' => 'Only what was left in an old profile. The person\'s other profile was not part of it'],
    'status' => ['requested' => 'Waiting for a second person', 'approved' => 'Approved', 'running' => 'Being erased', 'failed' => 'Stopped', 'completed' => 'Erased and checked', 'rejected' => 'Refused', 'canceled' => 'Taken back'],

    'stage' => [
        'addresses' => 'Close the ways in', 'files' => 'Files', 'messages' => 'Messages', 'tickets' => 'Ticket texts', 'ai' => 'AI records', 'sms' => 'SMS', 'surveys' => 'Survey comments',
        'automation' => 'Rule records', 'notifications' => 'Notifications', 'events' => 'Copies in the event history', 'profile' => 'Profile', 'copies' => 'Search index and copies', 'verification' => 'Count everything again',
    ],
    'class' => [
        'visitor_details' => 'Web visit details', 'identities' => 'Accounts and contact details', 'chat_addresses' => 'Chat addresses', 'files' => 'Files', 'message_versions' => 'Earlier versions of messages', 'messages' => 'Messages and notes',
        'drafts' => 'Unsent drafts', 'form_answers' => 'Form answers', 'ticket_summaries' => 'Ticket summaries', 'ticket_texts' => 'Texts in tickets', 'ticket_tags' => 'Tags that only this customer\'s tickets had', 'failed_jobs' => 'Messages in the list of failed work', 'ai_texts' => 'Texts given to the AI', 'sms' => 'SMS texts and numbers',
        'survey_comments' => 'Survey comments', 'open_surveys' => 'Open surveys', 'rule_traces' => 'Values compared by rules', 'notifications' => 'Notifications to staff', 'event_copies' => 'Words and addresses in the event history', 'notes' => 'Notes about the customer', 'profile' => 'Profile data',
        'merge_records' => 'Merge records', 'article_comments' => 'Comments on articles', 'search_entries' => 'Search entries', 'packages' => 'Data packages made earlier', 'report_files' => 'Report files with lists of tickets', 'upload_records' => 'Records of files that staff uploaded',
    ],
    'kept' => [
        'held_records' => ['title' => 'Conversations under a legal hold', 'reason' => 'A legal hold forbids deleting them. They can be erased when the hold is over.'],
        'held_addresses' => ['title' => 'Addresses of the chats under the hold', 'reason' => 'They belong to what the hold keeps. They stand apart from the chat, so that a new message does not land in it.'],
        'other_profiles' => ['title' => 'Other profiles of the same person', 'reason' => 'This request was only about the old profile. The other profile keeps its data and the conversations that moved there.'],
        'opt_outs' => ['title' => 'Numbers on the opt-out list', 'reason' => 'Without the number, the next SMS could go to somebody who said no.'],
        'audit_entries' => ['title' => 'Audit entries', 'reason' => 'The record of who did what cannot be changed. Personal details in it are hidden from now on.'],
        'ticket_shells' => ['title' => 'Empty tickets', 'reason' => 'Number, dates, status, team and tags that other tickets have too stay for the statistics. No text and no name is left in them.'],
        'reports' => ['title' => 'Figures in reports', 'reason' => 'Reports hold totals only. Nobody can be recognised in them.'],
    ],

    'erasures' => [
        'title' => 'Erasures', 'sub' => 'One person asks, another decides. What is erased cannot be brought back.',
        'new' => 'Request an erasure', 'open' => 'Open', 'closed' => 'Finished', 'table' => 'Erasure requests', 'show' => 'Show', 'reference' => 'Reference', 'status' => 'Status', 'asked' => 'Asked', 'by' => ':name, :time',
        'empty_open' => 'No open requests.', 'empty_closed' => 'No finished requests yet.', 'empty_hint' => 'A request can be made here, or on the customer\'s profile.',
        'form_title' => 'Request an erasure', 'form_lead' => 'This only opens a request. Nothing is erased until a second person has looked at it and approved it.',
        'find' => 'Find the customer', 'find_hint' => 'Name, username, phone number or player ID.', 'nobody' => 'No customer found.', 'change' => 'Choose another',
        'source' => 'Who asks for it?', 'scope' => 'What should go?', 'scope_full_hint' => 'Profile, all conversations with their files, ticket texts, SMS and everything else about this person.', 'scope_conversations_hint' => 'Only the conversations you choose. The profile stays, and the customer can go on writing.',
        'choose' => 'Conversations', 'conversation' => ':channel · :count messages', 'last' => 'last message :time', 'tickets' => 'tickets :list', 'no_conversations' => 'This customer has no conversations.',
        'notes' => 'What was asked, and how do you know who asked?', 'notes_hint' => 'At least 5 characters. Do not write names or numbers here: this text stays.',
        'already' => 'There is already an open request for this customer: :reference.', 'gone' => 'The data of this customer is already erased.', 'send' => 'Send the request', 'sent' => 'Request :reference is waiting for a second person.',
    ],

    'erasure' => [
        'title' => 'Erasure :reference', 'sub' => 'Everything that would go, everything that stays, and what stands in the way.',
        'asked_by' => 'Asked by :name on :time', 'decided_by' => 'Decided by :name on :time', 'notes' => 'Request', 'decision_note' => 'Note of the decision',
        'steps' => 'Steps', 'step_review' => 'Review', 'step_decide' => 'Decision by a second person', 'step_run' => 'Erasure', 'step_report' => 'Report',
        'blockers' => 'To settle first', 'blockers_none' => 'Nothing stands in the way.',
        'open_tickets' => 'These tickets are still open. Finish them first.', 'open_ticket' => 'Ticket #:number', 'hold_whole' => 'A legal hold covers this customer. Nothing can be erased until it is released.',
        'hold_part' => 'A legal hold covers :count of the conversations. Two duties stand against each other, and a person has to decide.', 'hold_part_one' => 'A legal hold covers one of the conversations. Two duties stand against each other, and a person has to decide.',
        'hold_reason' => 'Reason of the hold: :reason', 'hold_mark' => 'The conversation itself is marked "do not delete".', 'holds_link' => 'Show the legal holds',
        'hold_keep' => 'Keep what is under the hold and erase the rest', 'hold_wait' => 'Wait until the hold is released', 'hold_note' => 'Why? Name both duties.', 'hold_save' => 'Record the decision',
        'hold_decided' => ':name decided on :time: :decision', 'hold_decision' => ['keep_held' => 'keep what is under the hold, erase the rest', 'wait' => 'wait until the hold is released'],
        'merged_title' => 'This profile was merged into another one', 'merged_body' => 'Its conversations are in the other profile now. Say what is meant.',
        'merged_record_only' => 'Only what is left in this old profile', 'merged_record_only_hint' => 'The other profile keeps its data and the conversations that moved there.', 'merged_whole_family' => 'The whole person', 'merged_whole_family_hint' => 'The other profile goes too, with every conversation: :count profiles in all.',
        'family' => ':count profiles that were merged into one person go together.',
        'goes' => 'What will be erased', 'goes_table' => 'Counts by kind of data', 'class' => 'Kind of data', 'count' => 'How many', 'nothing' => 'Nothing is left to erase.', 'zero' => 'Nothing here: :list.',
        'unknown' => 'Not known now, because the search server does not answer: :list. It can be approved all the same. The erasure does not finish until the server answers and nothing is left there.', 'stays' => 'What stays, and why', 'legal' => 'Kept by law or duty', 'record' => 'Kept without identity', 'edit' => 'Change the reason', 'reason_for' => 'Reason for keeping: :what', 'save' => 'Save the reason', 'saved' => 'Saved.',
        'backups' => 'Backups are never edited. The last backup that still holds this data is deleted by :day at the latest, :days days from now.',
        'waiting_other' => 'Waiting for a second person. You asked for this, so you cannot approve it.', 'waiting_you' => 'You can decide: somebody else asked for this.',
        'approve' => 'Approve and erase', 'reject' => 'Refuse', 'cancel' => 'Take the request back',
        'approve_title' => 'Erase this data for good?', 'approve_body' => 'It starts at once and cannot be stopped or undone. Your name is recorded with it.', 'approve_type' => 'Type :reference to confirm', 'approve_note' => 'Note (optional)', 'approve_go' => 'Erase for good',
        'reject_title' => 'Refuse this request?', 'reject_body' => 'Nothing is erased. The reason stays in the record.', 'cancel_title' => 'Take the request back?', 'cancel_body' => 'Nothing is erased. The request stays in the list as taken back.', 'why' => 'Reason',
        'progress' => 'Erasure', 'progress_of' => ':done of :all steps done', 'stage_state' => ['waiting' => 'Waiting', 'running' => 'Working', 'done' => 'Done', 'failed' => 'Stopped'], 'erased_count' => ':count erased', 'found_count' => ':count found',
        'keep_open' => 'You can leave this page. It goes on by itself.',
        'failed_title' => 'The erasure stopped at ":stage"', 'failed_body' => 'What is erased is gone. The rest is still there. Try again; if it stops at the same place, give this reference to whoever looks after the system: :reference.', 'failed_hold' => 'A legal hold was made after the approval. Decide about it below, or wait until it is released, then go on.', 'failed_ticket' => 'A ticket of this customer was opened after the approval. Finish it, then go on.', 'retry' => 'Go on',
        'rest_title' => 'Conversations that were kept for the hold', 'rest_held' => ':count conversations are still under a legal hold. When it is released, the rest can be erased from here.', 'rest_free' => 'The hold is over. :count conversations are still here and can be erased now. That is a new request, and a second person decides on it.', 'rest_notes' => 'Why now?', 'rest_send' => 'Request the erasure of the rest',
        'report' => 'Report', 'report_lead' => 'You can give this to the customer or the regulator. It names no member of staff.', 'before' => 'Before', 'after' => 'After', 'why_kept' => 'Why it stays',
        'pdf' => 'Download as PDF', 'html' => 'Download as web page', 'annex' => 'With an English copy for a regulator', 'proof' => 'Proof', 'proof_lead' => 'Each step is an entry in the audit log. The day of an entry is sealed after midnight UTC.', 'seal' => ['sealed' => 'Sealed', 'pending' => 'Not sealed yet', 'mismatch' => 'Does not match its seal'],
        'nothing_left' => 'Everything was counted again at the end. Nothing was left.', 'profile_link' => 'Open the profile', 'entries_link' => 'Show in the audit log',
    ],

    'exports' => [
        'title' => 'Data packages', 'sub' => 'Everything a customer is entitled to see about themselves, as one download.',
        'new' => 'Make a package', 'form_title' => 'Make a data package', 'form_lead' => 'It is built in the background. Internal notes, labels and names of staff are never in it.', 'start' => 'Make the package', 'started' => 'The package is being made.',
        'table' => 'Data packages', 'asked' => 'Asked', 'state' => 'State', 'contents' => 'Contents', 'status' => ['queued' => 'Waiting', 'running' => 'Being made', 'ready' => 'Ready', 'failed' => 'Failed', 'expired' => 'Removed'],
        'part' => ['profile' => 'Profile', 'tickets' => 'Tickets', 'messages' => 'Messages', 'files' => 'Files', 'ratings' => 'Ratings', 'sms' => 'SMS', 'choices' => 'Choices about messages', 'history' => 'What was done with the data'],
        'collecting' => 'Collecting: :what', 'document' => 'Writing the document', 'until' => 'Until :time', 'download' => 'Download', 'files' => 'Files (:count)', 'yours_only' => 'Only :name can download it.', 'again' => 'Make it again',
        'failed' => ['erased' => 'The data of this customer is being erased.', 'no_permission' => 'The permission was missing when it was built.', 'other' => 'Something went wrong. Reference: :reference'],
        'files_title' => 'Files of this customer', 'files_lead' => 'The package lists the files by these names. The links work for :minutes minutes and are made new each time you open this.', 'file_blocked' => 'Stopped by the virus check', 'files_empty' => 'No files.',
        'hand_over' => 'How to hand it over', 'hand_over_steps' => ['Make sure you are talking to the customer themselves.', 'Download the package and look into the PDF: is it the right person?', 'Give it to them on a way they agreed to, for example a USB stick or an encrypted e-mail. This system does not send it.', 'Open "Files" and pass on the files they ask for.', 'Delete your own copy afterwards. The one here is removed after :days days.'],
        'empty' => 'No packages yet.', 'empty_hint' => 'Make one here or on the customer\'s profile.', 'pdf_note' => 'The PDF shows the latest :rows rows of a long list. The web page and the JSON files in the package have all of them.',
    ],

    'package' => [
        'title' => 'Your data', 'lead' => 'This is what this company\'s support system holds about you.', 'left_out' => 'Notes, labels and reasons that staff write for each other are not included, and staff are named by their role. Links to your files are given separately, because they work for a short time only.',
        'nothing' => 'Nothing.', 'yes' => 'Yes', 'cut' => 'The latest :shown of :count. All of them are in :file and in report.html.',
        'section' => ['profile' => 'Profile', 'tickets' => 'Tickets', 'messages' => 'Messages', 'files' => 'Files', 'ratings' => 'Ratings', 'sms' => 'SMS sent to you', 'choices' => 'Your choices about messages', 'history' => 'What was done with your data'],
        'field' => ['field' => 'What', 'value' => 'Value', 'source' => 'Where from', 'since' => 'Since', 'number' => 'Ticket', 'subject' => 'Subject', 'status' => 'Status', 'created_at' => 'Opened', 'closed_at' => 'Closed', 'at' => 'Time (UTC)', 'conversation' => 'Conversation', 'from' => 'From', 'text' => 'Text', 'files' => 'Files',
            'name' => 'File', 'kind' => 'Kind', 'bytes' => 'Bytes', 'score' => 'Rating (1 to 5)', 'comment' => 'Comment', 'to' => 'Number', 'choice' => 'Choice', 'ended_at' => 'Ended', 'action' => 'What', 'by' => 'By'],
        'word' => ['customer' => 'You', 'agent' => 'An agent', 'supervisor' => 'A supervisor', 'ai' => 'The AI assistant', 'system' => 'The system', 'staff' => 'Staff', 'api_key' => 'A connected system', 'telegram' => 'Telegram', 'webchat' => 'Web chat', 'api' => 'A connected system', 'channel_auto' => 'The chat app', 'detected' => 'Recognised', 'geoip' => 'Your connection', 'inbound_stop' => 'Your message', 'rule' => 'The system',
            'sms_opt_out' => 'No SMS', 'no_marketing' => 'No marketing', 'display_name' => 'Name', 'username' => 'Username', 'phone' => 'Phone', 'language' => 'Language', 'country' => 'Country', 'tags' => 'Tags', 'blocked' => 'Blocked', 'account_telegram' => 'Telegram account', 'account_web' => 'Web visitor', 'account_phone' => 'Phone number', 'account_email' => 'E-mail', 'account_telegram_username' => 'Telegram username', 'account_telegram_first_name' => 'First name on Telegram', 'account_telegram_last_name' => 'Last name on Telegram',
            'photo' => 'Photo', 'video' => 'Video', 'voice' => 'Voice message', 'audio' => 'Audio', 'document' => 'Document', 'sticker' => 'Sticker', 'file' => 'File', 'responsible_gaming_set' => 'Responsible gaming: set', 'responsible_gaming_cleared' => 'Responsible gaming: ended'],
    ],

    'report' => [
        'title' => 'Erasure report :reference', 'mark' => ':reference · erased :at', 'annex' => 'English copy', 'lead' => 'Personal data was erased from the support system. This report says what was erased, what was kept and why, and until when backups still hold it.',
        'what' => 'Detail', 'value' => 'Value', 'company' => 'Company', 'customer' => 'Customer number', 'source' => 'Reason', 'scope' => 'Extent', 'requested' => 'Asked', 'approved' => 'Approved', 'second_person' => 'by a second person', 'finished' => 'Finished',
        'erased' => 'Erased', 'erased_lead' => 'Each kind of data was counted before and after.', 'class' => 'Kind of data', 'before' => 'Before', 'after' => 'After', 'kept' => 'Kept', 'kept_lead' => 'These records stay, for the reasons given.', 'count' => 'How many', 'why' => 'Why',
        'hold' => 'Legal hold', 'hold_body' => 'Legal holds that covered part of the data: :count. On :at a person decided to keep what they cover and to erase the rest. The reason:',
        'backups' => 'Backups', 'backups_body' => 'Backups are not edited. The last backup that still holds the erased data is deleted by :day at the latest. This day follows from how long backups are kept: :days days.',
        'proof' => 'Proof', 'proof_lead' => 'Each step is an entry in an audit log that nobody can change. Every day of that log is closed with a seal.', 'time' => 'Time', 'step' => 'Step', 'entry' => 'Entry', 'seal' => 'Seal of that day', 'seal_sealed' => 'sealed', 'seal_pending' => 'not sealed yet', 'seal_mismatch' => 'does not match',
    ],

    'error' => [
        'already_open' => 'There is already an open request for this customer: :reference.', 'no_conversations' => 'Choose at least one conversation of this customer.', 'own_request' => 'You asked for this erasure. A second person has to decide.', 'not_yours' => 'Only the person who asked can take a request back.',
        'wrong_state' => 'This request has moved on. Load the page again.', 'merged_scope_missing' => 'Say first which of the merged profiles is meant.', 'open_tickets' => 'There are open tickets. Finish them first.', 'hold_whole' => 'A legal hold covers this customer. Nothing can be erased until it is released.', 'hold_undecided' => 'A legal hold covers part of this data. Record a decision about it first.',
        'changed_since' => 'Something in this request has changed since you opened it. Look at the review again, then decide.', 'nothing_to_change' => 'There is nothing to change.', 'reference' => 'This is not the reference of the request.', 'export_erased' => 'The data of this customer was erased. The erasure report is the last document about it.', 'export_running' => 'The data of this customer is being erased, so no package can be made. The erasure report will be the last document about it.',
        'customer_erased' => 'The data of this customer was erased. Nothing can be written into the profile.', 'customer_running' => 'The data of this customer is being erased. Nothing can be written into the profile.',
    ],
];
