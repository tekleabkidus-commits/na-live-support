<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Doc 15 FR-01, FR-03 — the words of the dictionary
|--------------------------------------------------------------------------
|
| One place says what every number is called, what it means and what it leaves out. The page, the dashboard, the export and
| the API read the same words, so no screen explains a formula of its own.
|
*/

return [
    'not_found' => 'There is no such number, list or report.',
    'unreadable' => 'There is a character in it that cannot be read. Type it again instead of pasting it.',

    'metric' => [
        // ── Agent ───────────────────────────────────────────────────────────
        'agent_handled' => [
            'label' => 'Tickets handled',
            'formula' => 'Tickets on which a person answered the customer.',
            'counts' => 'One for each ticket and person, on the day of that person’s first reply there.',
        ],
        'agent_resolved' => [
            'label' => 'Tickets resolved by people',
            'formula' => 'Times a person set a ticket to resolved.',
            'counts' => 'A ticket that is reopened and resolved again counts twice, on both days.',
        ],
        'agent_reopen_rate' => [
            'label' => 'Reopened after a person',
            'formula' => 'Of the tickets that people resolved, the share that was opened again.',
            'counts' => 'The reopening counts on the day it happened, for the person who had resolved the ticket.',
            'of' => 'Reopened',
            'per' => 'Resolved by people',
        ],
        'agent_escalated' => [
            'label' => 'Tickets escalated',
            'formula' => 'Times a ticket was escalated to a supervisor, a department or a named person.',
            'counts' => 'Every escalation, on the day it happened.',
        ],
        'tickets_frt' => [
            'label' => 'First reply time',
            'formula' => 'From the creation of a ticket to the first reply a person sent to the customer.',
            'counts' => 'One time for each ticket, on the day of that reply. Answers of the AI and internal notes do not count as a reply.',
        ],
        'agent_response_time' => [
            'label' => 'Response time',
            'formula' => 'From the first customer message that nobody had answered to the reply of a person.',
            'counts' => 'Every reply that ended such a wait, on the day it was sent.',
        ],
        'tickets_resolution_time' => [
            'label' => 'Resolution time',
            'formula' => 'From the creation of a ticket to the resolution that still stands.',
            'counts' => 'One time for each resolved ticket, on the day it was resolved.',
        ],
        'csat_human_avg' => [
            'label' => 'Satisfaction with people',
            'formula' => 'The average of the ratings, 1 to 5, that customers gave after a person had resolved their ticket.',
            'counts' => 'One rating for each survey, the newest answer, on the day it was given.',
        ],
        'csat_human_count' => [
            'label' => 'Ratings for people',
            'formula' => 'Ratings that customers gave after a person had resolved their ticket.',
            'counts' => 'One for each answered survey.',
        ],
        'agent_ai_assist_rate' => [
            'label' => 'Replies written with the AI',
            'formula' => 'Of the replies people sent, the share that began as a suggestion of the AI.',
            'counts' => 'Suggestions that were sent, changed or unchanged.',
            'of' => 'Sent from a suggestion',
            'per' => 'Replies sent by people',
        ],
        'agent_ai_assists' => [
            'label' => 'AI suggestions used',
            'formula' => 'Suggestions of the AI that a person sent to a customer.',
            'counts' => 'Sent as they were, or changed first.',
        ],
        'agent_active_time' => [
            'label' => 'Active time',
            'formula' => 'Stretches of five minutes in which a person sent a message or worked on a ticket, added up.',
            'counts' => 'It is a measure of activity, not of presence or of hours worked.',
        ],
        'agent_tickets_per_active_hour' => [
            'label' => 'Tickets per active hour',
            'formula' => 'Tickets handled, divided by the active hours.',
            'counts' => 'Both sides are counted in the same period.',
            'of' => 'Tickets handled',
            'per' => 'Active time',
        ],
        'agent_macros_used' => [
            'label' => 'Macros and saved replies used',
            'formula' => 'Times a macro or a saved reply was used on a ticket.',
            'counts' => 'Every use, on the day it happened.',
        ],

        // ── Team and queue ──────────────────────────────────────────────────
        'queue_volume_in' => [
            'label' => 'Into the queue',
            'formula' => 'Times a ticket began to wait in a queue without a person.',
            'counts' => 'A ticket that comes back to the queue counts again.',
        ],
        'queue_volume_out' => [
            'label' => 'Out of the queue',
            'formula' => 'Times a ticket stopped waiting in a queue.',
            'counts' => 'Because a person got it, because it moved to another queue, or because it ended.',
        ],
        'tickets_backlog' => [
            'label' => 'Backlog',
            'formula' => 'Tickets that were open at the end of the period.',
            'counts' => 'Every ticket that was neither resolved, closed nor spam at that moment, with a person or without one.',
        ],
        'tickets_backlog_age' => [
            'label' => 'Backlog by age',
            'formula' => 'The open tickets at the end of the period, by the day they were created.',
            'counts' => 'The same tickets as the backlog, sorted into age groups.',
        ],
        'team_utilisation' => [
            'label' => 'Room in use',
            'formula' => 'Open tickets of the people in a team, divided by the number of tickets they can take.',
            'counts' => 'The open tickets at the end of the period.',
            'of' => 'Open tickets with a person',
            'per' => 'Room',
        ],
        'team_balance' => [
            'label' => 'Balance of the work',
            'formula' => 'The open tickets of the person with the most, divided by those of the person with the fewest.',
            'counts' => 'People who had at least one open ticket at the end of the period. 1 means that everybody has the same.',
            'of' => 'The most',
            'per' => 'The fewest',
        ],
        'queue_throughput' => [
            'label' => 'Assigned per hour',
            'formula' => 'Tickets that a person got from the queue, divided by the hours that passed.',
            'counts' => 'All hours of the day. An hour that is still running is not counted as a whole one.',
        ],
        'queue_wait' => [
            'label' => 'Wait in the queue',
            'formula' => 'From the moment a ticket began to wait in a queue to the moment a person got it.',
            'counts' => 'Waits that ended with a person, on the day they ended.',
        ],
        'queue_wait_max' => [
            'label' => 'Longest wait in the queue',
            'formula' => 'The longest time a ticket waited in a queue before a person got it.',
            'counts' => 'Waits that ended with a person, on the day they ended.',
        ],
        'queue_starved' => [
            'label' => 'Waited too long',
            'formula' => 'Tickets that the routing moved forward because they had waited too long.',
            'counts' => 'Every time it happened.',
        ],
        'queue_no_skill' => [
            'label' => 'Nobody with the skill',
            'formula' => 'Times nobody in the queue had the skill that a ticket needed.',
            'counts' => 'Every time the routing looked and found nobody.',
        ],
        'tickets_rescued' => [
            'label' => 'Tickets rescued',
            'formula' => 'Tickets that were taken back from a person who had gone quiet or had lost the connection.',
            'counts' => 'Every rescue, on the day it happened.',
        ],
        'tickets_transferred' => [
            'label' => 'Tickets transferred',
            'formula' => 'Times a ticket was moved to another department or queue.',
            'counts' => 'Every transfer, on the day it happened.',
        ],
        'automation_runs' => [
            'label' => 'Automation runs',
            'formula' => 'Times an automation rule matched a ticket and ran.',
            'counts' => 'Only runs whose conditions matched.',
        ],
        'tickets_merge_rate' => [
            'label' => 'Merged tickets',
            'formula' => 'Of the tickets created, the share that was merged into another one.',
            'counts' => 'The merge counts on the day it happened.',
            'of' => 'Merged',
            'per' => 'Created',
        ],

        // ── Customer ────────────────────────────────────────────────────────
        'tickets_created' => [
            'label' => 'Tickets created',
            'formula' => 'Tickets that were opened.',
            'counts' => 'Every ticket once, on the day it was opened.',
        ],
        'tickets_closed' => [
            'label' => 'Tickets closed',
            'formula' => 'Times a ticket was closed.',
            'counts' => 'By a person, by the customer or by the clock.',
        ],
        'tickets_resolved' => [
            'label' => 'Tickets resolved',
            'formula' => 'Times a ticket was set to resolved, by a person or without one.',
            'counts' => 'A ticket that is reopened and resolved again counts twice, on both days.',
        ],
        'customers_repeat_rate' => [
            'label' => 'Came back',
            'formula' => 'New tickets and reopenings within 30 days of a resolution, divided by the resolutions.',
            'counts' => 'A customer who had to come again was not really helped the first time.',
            'of' => 'Came back within 30 days',
            'per' => 'Resolved',
        ],
        'customers_repeats' => [
            'label' => 'Customers who came back',
            'formula' => 'New tickets and reopenings within 30 days of the resolution of a customer’s earlier ticket.',
            'counts' => 'On the day the customer came back.',
        ],
        'customers_intents' => [
            'label' => 'What customers asked about',
            'formula' => 'Customer messages by the topic that the AI recognised.',
            'counts' => 'One for each message that was given a topic.',
        ],
        'csat_distribution' => [
            'label' => 'Ratings by score',
            'formula' => 'How many customers gave each rating, from 1 to 5.',
            'counts' => 'One rating for each survey, the newest answer, on the day it was given.',
        ],
        'csat_avg' => [
            'label' => 'Satisfaction',
            'formula' => 'The average of all ratings, 1 to 5.',
            'counts' => 'One rating for each survey, the newest answer, on the day it was given.',
        ],
        'csat_answer_rate' => [
            'label' => 'Surveys answered',
            'formula' => 'Of the surveys sent, the share that was answered.',
            'counts' => 'The survey counts on the day it was sent, the answer on the day it was given.',
            'of' => 'Answered',
            'per' => 'Sent',
        ],
        'kb_deflection_rate' => [
            'label' => 'Helped by an article',
            'formula' => 'Of the chats in which a customer read or was given an article, the share with no ticket in the next 24 hours.',
            'counts' => 'One for each article and chat.',
            'of' => 'Without a ticket',
            'per' => 'Read or was given an article',
        ],
        'kb_deflected' => [
            'label' => 'Tickets avoided by articles',
            'formula' => 'Times a customer read or was given an article and opened no ticket in the next 24 hours.',
            'counts' => 'One for each article and chat.',
        ],
        'kb_views' => [
            'label' => 'Article views',
            'formula' => 'Times an article was opened.',
            'counts' => 'Every opening, in every place where articles can be read.',
        ],
        'kb_inserts' => [
            'label' => 'Articles put into replies',
            'formula' => 'Times a person put an article into a reply.',
            'counts' => 'Every time, on the day it was done.',
        ],
        'kb_helpful_rate' => [
            'label' => 'Found helpful',
            'formula' => 'Of the votes on articles, the share that said “helpful”.',
            'counts' => 'One vote for each reader and article, the newest one.',
            'of' => 'Helpful',
            'per' => 'All votes',
        ],
        'kb_vote_anomalies' => [
            'label' => 'Unusual votes',
            'formula' => 'Times the votes on an article looked like they were not real.',
            'counts' => 'Every warning, on the day it was raised.',
        ],
        'customers_new' => [
            'label' => 'New customers',
            'formula' => 'Customers who got in touch for the first time.',
            'counts' => 'One for each new profile.',
        ],
        'customers_merged' => [
            'label' => 'Merged customers',
            'formula' => 'Profiles that turned out to be the same person and were joined.',
            'counts' => 'Every merge, on the day it happened.',
        ],

        // ── AI ──────────────────────────────────────────────────────────────
        'ai_contacts' => [
            'label' => 'Conversations with the AI',
            'formula' => 'Requests that a customer brought to the AI.',
            'counts' => 'One request runs until the AI solves it, hands it over, or the customer says nothing for 24 hours.',
        ],
        'ai_resolution_rate' => [
            'label' => 'Solved by the AI',
            'formula' => 'Of the requests that reached the AI, the share it solved without a person.',
            'counts' => 'Requests that are still running are left out until they end.',
            'of' => 'Solved',
            'per' => 'Requests',
        ],
        'ai_reopen_rate' => [
            'label' => 'Came back after the AI',
            'formula' => 'Of the requests the AI solved, the share in which the customer needed help again.',
            'counts' => 'Within the reopening time of your ticket settings.',
            'of' => 'Came back',
            'per' => 'Solved by the AI',
        ],
        'csat_ai_avg' => [
            'label' => 'Satisfaction with the AI',
            'formula' => 'The average of the ratings, 1 to 5, that customers gave after the AI had solved their request.',
            'counts' => 'One rating for each survey, the newest answer, on the day it was given.',
        ],
        'csat_ai_count' => [
            'label' => 'Ratings for the AI',
            'formula' => 'Ratings that customers gave after the AI had solved their request.',
            'counts' => 'One for each answered survey.',
        ],
        'ai_handoff_rate' => [
            'label' => 'Handed over to people',
            'formula' => 'Of the requests that reached the AI, the share it handed over to a person.',
            'counts' => 'Requests that are still running are left out until they end.',
            'of' => 'Handed over',
            'per' => 'Requests',
        ],
        'ai_handoffs' => [
            'label' => 'Handovers',
            'formula' => 'Times the AI handed a customer over to a person.',
            'counts' => 'Every handover, with its reason.',
        ],
        'ai_confidence' => [
            'label' => 'How sure the AI was',
            'formula' => 'Decisions of the AI, in ten steps from unsure to sure.',
            'counts' => 'One for each decision that carried a confidence.',
        ],
        'ai_confidence_kept' => [
            'label' => 'Really solved',
            'formula' => 'Of the decisions of the AI, the share that ended in a solution that stood.',
            'counts' => 'One for each decision that carried a confidence.',
            'of' => 'Solved',
            'per' => 'Decisions',
        ],
        'ai_confidence_claimed' => [
            'label' => 'Confidence the AI gave',
            'formula' => 'The average confidence that the AI put on its own decisions.',
            'counts' => 'One for each decision that carried a confidence.',
        ],
        'ai_unanswered' => [
            'label' => 'Questions without an answer',
            'formula' => 'Questions for which the AI found nothing in the knowledge base.',
            'counts' => 'Every such question, by topic.',
        ],
        'ai_cost' => [
            'label' => 'Cost of the AI',
            'formula' => 'What the calls to the AI providers cost, by the price that was in force at the time.',
            'counts' => 'Every call, also those that failed after they had been charged.',
        ],
        'ai_tokens' => [
            'label' => 'Tokens used',
            'formula' => 'Tokens that were sent to the AI providers and came back.',
            'counts' => 'Every call.',
        ],
        'ai_cost_per_resolution' => [
            'label' => 'Cost per solved request',
            'formula' => 'The whole cost of the AI, divided by the requests it solved.',
            'counts' => 'The cost of requests that were not solved is part of it.',
            'of' => 'Cost of the AI',
            'per' => 'Solved by the AI',
        ],
        'ai_answer_time' => [
            'label' => 'Answer time of the AI',
            'formula' => 'How long the AI needed for one answer.',
            'counts' => 'Every call that gave an answer.',
        ],
        'ai_anomalies' => [
            'label' => 'Unusual patterns',
            'formula' => 'Times the AI supervisor reported a pattern that was out of the ordinary.',
            'counts' => 'Every report, on the day it was raised.',
        ],
        'ai_provider_changes' => [
            'label' => 'Changes of an AI provider',
            'formula' => 'Times an AI provider went down, became slow or came back.',
            'counts' => 'Every change of state.',
        ],

        // ── Telegram ────────────────────────────────────────────────────────
        'telegram_messages_in' => [
            'label' => 'Messages received',
            'formula' => 'Messages that customers sent on Telegram.',
            'counts' => 'Every message once, also when Telegram delivered it twice.',
        ],
        'telegram_messages_out' => [
            'label' => 'Messages sent',
            'formula' => 'Messages that were sent to customers on Telegram.',
            'counts' => 'By people, by the AI and by the system. Internal notes are left out.',
        ],
        'telegram_delivery_rate' => [
            'label' => 'Delivered',
            'formula' => 'Of the messages sent on Telegram, the share that Telegram accepted.',
            'counts' => 'A message that failed and went out later counts as delivered.',
            'of' => 'Delivered',
            'per' => 'Sent',
        ],
        'telegram_failures' => [
            'label' => 'Messages that failed',
            'formula' => 'Messages on Telegram that did not go out.',
            'counts' => 'Messages whose last state is “failed”, by reason.',
        ],
        'telegram_media' => [
            'label' => 'Files and pictures',
            'formula' => 'Pictures, voice messages, videos and documents on Telegram.',
            'counts' => 'Every file, in both directions.',
        ],
        'telegram_active_chats' => [
            'label' => 'Active chats per day',
            'formula' => 'Chats on Telegram with at least one message, as an average for each day.',
            'counts' => 'A chat counts once a day, however many messages it had.',
        ],
        'telegram_line_availability' => [
            'label' => 'Lines working',
            'formula' => 'Of the time in which a line was connected, the share in which it worked.',
            'counts' => 'Bots and business accounts. A pause that the owner chose counts as down.',
            'of' => 'Down',
            'per' => 'Connected',
        ],
        'telegram_windows_expired' => [
            'label' => 'Reply windows missed',
            'formula' => 'Chats whose reply window closed while the customer was still waiting for an answer.',
            'counts' => 'Every window that closed.',
        ],
        'telegram_reengagement_rate' => [
            'label' => 'Came back after an invitation',
            'formula' => 'Of the customers who got an SMS because their Telegram window had closed, the share who wrote again.',
            'counts' => 'A customer who wrote on Telegram after the SMS.',
            'of' => 'Wrote again',
            'per' => 'Invited by SMS',
        ],
        'telegram_windows_calibrated' => [
            'label' => 'Reply window shortened',
            'formula' => 'Times the system shortened its reply window because Telegram had closed one early.',
            'counts' => 'Every correction.',
        ],
        'telegram_blocked' => [
            'label' => 'Blocked the bot',
            'formula' => 'Customers who blocked a Telegram bot.',
            'counts' => 'Every time it happened.',
        ],

        // ── Live Chat ───────────────────────────────────────────────────────
        'livechat_loads' => [
            'label' => 'Widget shown',
            'formula' => 'Times the chat button appeared on a website.',
            'counts' => 'Counted by the widget itself, for each day.',
        ],
        'livechat_opens' => [
            'label' => 'Widget opened',
            'formula' => 'Times a visitor opened the chat.',
            'counts' => 'Counted by the widget itself, for each day.',
        ],
        'livechat_chats_started' => [
            'label' => 'Chats started',
            'formula' => 'Chats in which the visitor wrote a first message.',
            'counts' => 'Every chat once, on the day of that message.',
        ],
        'livechat_ai_resolved' => [
            'label' => 'Solved by the AI',
            'formula' => 'Requests in Live Chat that the AI solved without a person.',
            'counts' => 'On the day they were solved.',
        ],
        'livechat_handoffs' => [
            'label' => 'Handed over to people',
            'formula' => 'Times the AI handed a visitor over to a person.',
            'counts' => 'Every handover, with its reason.',
        ],
        'livechat_wait' => [
            'label' => 'Wait for a person',
            'formula' => 'How long a visitor waited in the queue until a person got the chat.',
            'counts' => 'Waits that ended with a person, on the day they ended.',
        ],
        'livechat_wait_kept' => [
            'label' => 'Promised wait kept',
            'formula' => 'Of the visitors who were told how long they would wait, the share for whom it was true.',
            'counts' => 'Waits that ended with a person after a time had been shown.',
            'of' => 'Kept',
            'per' => 'Promised',
        ],
        'livechat_error_rate' => [
            'label' => 'Errors of the widget',
            'formula' => 'Of the times the widget was shown, the share in which it failed.',
            'counts' => 'Counted by the widget itself: errors in the chat, and websites that did not let it start.',
            'of' => 'Failed',
            'per' => 'Shown',
        ],
        'livechat_proactive_rate' => [
            'label' => 'Invitations accepted',
            'formula' => 'Of the invitations the widget showed by itself, the share that a visitor accepted.',
            'counts' => 'Counted by the widget itself, for each day.',
            'of' => 'Accepted',
            'per' => 'Shown',
        ],

        // ── SMS ─────────────────────────────────────────────────────────────
        'sms_sent' => [
            'label' => 'SMS sent',
            'formula' => 'SMS that a gateway accepted.',
            'counts' => 'One for each message, however many parts it had.',
        ],
        'sms_delivered' => [
            'label' => 'SMS delivered',
            'formula' => 'SMS that reached the phone, by the receipt of the operator.',
            'counts' => 'On the day the SMS was sent.',
        ],
        'sms_undelivered' => [
            'label' => 'SMS not delivered',
            'formula' => 'SMS that did not reach the phone, by the receipt of the operator.',
            'counts' => 'On the day the SMS was sent.',
        ],
        'sms_expired' => [
            'label' => 'SMS without an answer',
            'formula' => 'SMS for which no receipt had come when the waiting time was over.',
            'counts' => 'On the day the SMS was sent.',
        ],
        'sms_failed' => [
            'label' => 'SMS that failed',
            'formula' => 'SMS that no gateway accepted.',
            'counts' => 'Messages whose last state is “failed”, by reason.',
        ],
        'sms_delivery_rate' => [
            'label' => 'SMS delivered, share',
            'formula' => 'Of the SMS sent, the share that reached the phone.',
            'counts' => 'By the receipt of the operator. An SMS that still waits for its receipt counts as not delivered yet.',
            'of' => 'Delivered',
            'per' => 'Sent',
        ],
        'sms_cost' => [
            'label' => 'Cost of SMS',
            'formula' => 'What the SMS cost, by the price of the gateway and the country at the time.',
            'counts' => 'Every SMS that a gateway accepted.',
        ],
        'sms_cost_per_message' => [
            'label' => 'Cost per SMS',
            'formula' => 'The cost of all SMS, divided by the number of SMS sent.',
            'counts' => 'A long SMS has several parts and costs more.',
            'of' => 'Cost of SMS',
            'per' => 'SMS sent',
        ],
        'sms_segments' => [
            'label' => 'SMS parts',
            'formula' => 'Parts into which the SMS were split.',
            'counts' => 'The operator charges for each part. Amharic text needs more parts than English.',
        ],
        'sms_optout_rate' => [
            'label' => 'Said no to SMS',
            'formula' => 'Customers who asked to get no more SMS, divided by the SMS sent.',
            'counts' => 'The request counts on the day it came.',
            'of' => 'Said no',
            'per' => 'SMS sent',
        ],
        'sms_skipped' => [
            'label' => 'SMS held back',
            'formula' => 'SMS that a protection rule kept from going out.',
            'counts' => 'Every one, by reason. They cost nothing.',
        ],
        'sms_receipt_time' => [
            'label' => 'Time to delivery',
            'formula' => 'From sending an SMS to the receipt that it arrived.',
            'counts' => 'SMS that were delivered.',
        ],
        'sms_receipts_missing' => [
            'label' => 'Receipts missing',
            'formula' => 'Of the SMS sent, the share for which the operator sent no receipt at all.',
            'counts' => 'An SMS counts here a day after it was sent.',
            'of' => 'No receipt',
            'per' => 'Sent',
        ],
        'sms_contradictions' => [
            'label' => 'Contradicting receipts',
            'formula' => 'SMS for which the operator first said one thing and then the opposite.',
            'counts' => 'Every such SMS once.',
        ],

        // ── SLA ─────────────────────────────────────────────────────────────
        'sla_attainment' => [
            'label' => 'SLA promises kept',
            'formula' => 'Of the promises that ended, the share that was kept: kept ÷ (kept + broken).',
            'counts' => 'Each promise on its own: first reply, next reply and resolution. A promise that is still running is left out.',
            'of' => 'Kept',
            'per' => 'Broken',
        ],
        'sla_met' => [
            'label' => 'Promises kept',
            'formula' => 'SLA promises that were fulfilled in time.',
            'counts' => 'On the day they were fulfilled.',
        ],
        'sla_breaches' => [
            'label' => 'Promises broken',
            'formula' => 'SLA promises whose time ran out.',
            'counts' => 'On the day the time ran out, also if the reply came later.',
        ],
        'sla_time_to_breach' => [
            'label' => 'Time until broken',
            'formula' => 'From the start of an SLA clock to the moment its time ran out.',
            'counts' => 'Promises that were broken.',
        ],
        'sla_warnings' => [
            'label' => 'SLA warnings',
            'formula' => 'Promises that came close to their limit.',
            'counts' => 'One for each promise that was warned about.',
        ],
        'sla_save_rate' => [
            'label' => 'Saved after a warning',
            'formula' => 'Of the promises with a warning, the share that was still kept.',
            'counts' => 'Promises that have ended.',
            'of' => 'Kept after a warning',
            'per' => 'Warned',
        ],
        'sla_pause_share' => [
            'label' => 'Time on pause',
            'formula' => 'Of the time in which SLA clocks were open, the share in which they stood still.',
            'counts' => 'Promises that have ended.',
            'of' => 'On pause',
            'per' => 'Whole time',
        ],
        'sla_pause_time' => [
            'label' => 'Paused time by reason',
            'formula' => 'The time in which SLA clocks stood still, added up.',
            'counts' => 'Every pause, on the day it ended. Where two reasons hold the same clock, the time belongs to the one that came first.',
        ],

        // ── Platform ────────────────────────────────────────────────────────
        'signin_failure_rate' => [
            'label' => 'Failed sign-ins, share',
            'formula' => 'Of all attempts to sign in, the share that failed: failed ÷ (failed + succeeded).',
            'counts' => 'Attempts of staff.',
            'of' => 'Failed',
            'per' => 'Succeeded',
        ],
        'signin_failures' => [
            'label' => 'Failed sign-ins',
            'formula' => 'Attempts to sign in that failed.',
            'counts' => 'Attempts of staff, by reason.',
        ],
        'rights_high_risk' => [
            'label' => 'High-risk rights given',
            'formula' => 'Times somebody was given a right that can do great harm.',
            'counts' => 'Every such right, on the day it was given.',
        ],
        'rights_denied' => [
            'label' => 'Refused for lack of a right',
            'formula' => 'Times somebody tried something they had no right to do.',
            'counts' => 'Counted by the rights check itself, for each day.',
        ],
        'tokens_unused' => [
            'label' => 'API keys nobody uses',
            'formula' => 'API keys that had not been used for 90 days at the end of the period.',
            'counts' => 'Keys that still work.',
        ],
        'audit_volume' => [
            'label' => 'Entries in the audit log',
            'formula' => 'Entries that were written to the audit log.',
            'counts' => 'Every entry, for each day.',
        ],
        'automation_guarded' => [
            'label' => 'Automation loops stopped',
            'formula' => 'Times the system stopped a rule that had started itself again and again.',
            'counts' => 'Every stop.',
        ],
        'exports_transcripts' => [
            'label' => 'Transcripts exported',
            'formula' => 'Times somebody took a conversation out of the system as a file.',
            'counts' => 'Every export.',
        ],
        'retention_runs' => [
            'label' => 'Clean-up runs',
            'formula' => 'Times old data was removed by the retention rules.',
            'counts' => 'Every run that finished.',
        ],
        'sms_gateway_changes' => [
            'label' => 'Changes of an SMS gateway',
            'formula' => 'Times an SMS gateway went down, became slow or came back.',
            'counts' => 'Every change of state.',
        ],

        // ── Now ─────────────────────────────────────────────────────────────
        'live_waiting' => ['label' => 'Waiting', 'formula' => 'Tickets that wait in a queue without a person at this moment.', 'counts' => 'The live counters of the queues.'],
        'live_oldest_wait' => ['label' => 'Oldest wait', 'formula' => 'How long the ticket at the front has been waiting.', 'counts' => 'The live counters of the queues.'],
        'live_active_chats' => ['label' => 'Active chats', 'formula' => 'Open tickets that a person works on at this moment.', 'counts' => 'The live counters of the people.'],
        'live_agents_online' => ['label' => 'Agents online', 'formula' => 'People who are signed in and take work at this moment.', 'counts' => 'People who are away are shown on their own.'],
        'live_sla_at_risk' => ['label' => 'SLA at risk', 'formula' => 'Promises that will be broken soon if nobody answers.', 'counts' => 'Promises that have reached their warning time.'],
        'live_breaches_today' => ['label' => 'Breaches today', 'formula' => 'SLA promises that were broken since midnight.', 'counts' => 'In the time zone of your organisation.'],
        'live_alerts' => ['label' => 'Alerts now', 'formula' => 'Alerts that nobody has dealt with yet.', 'counts' => 'Alerts of the live floor.'],
    ],

    'how' => ['median' => 'median', 'p90' => '90th percentile', 'avg' => 'average', 'count' => 'count', 'sum' => 'sum', 'max' => 'longest', 'running' => 'at the end', 'rate' => 'share', 'now' => 'now'],
    'how_sentence' => [
        'median' => 'Median: half of the values are shorter, half are longer. One extreme case does not move it.',
        'p90' => '90th percentile: nine of ten values are shorter than this.',
        'avg' => 'Average: all values added up and divided by how many there are.',
        'count' => 'Count: how many there were in the period.',
        'sum' => 'Sum: all values of the period added up.',
        'max' => 'The highest value of the period.',
        'running' => 'The state at the end of the period, not a sum of its days.',
        'rate' => 'One count divided by the other, over the whole period. It is never an average of daily shares.',
        'now' => 'The state at this moment.',
    ],
    'clock' => ['business' => 'business hours', 'calendar' => 'all hours'],
    'clock_sentence' => [
        'business' => 'Business hours: time outside the opening hours is not counted.',
        'calendar' => 'All hours: nights, weekends and holidays are counted.',
    ],
    'excluded' => 'Spam, test conversations and tickets that were merged away are never counted.',
    'note' => [
        'merged' => 'A ticket that was merged into another one counts as part of that one.',
        'merged_contact' => 'A ticket that was merged later still counts as created: the customer did get in touch.',
        'event_team' => 'The team is the one the person was in on that day. Moving people later does not change the past.',
        'reopened' => 'A ticket that was reopened is measured up to its last resolution.',
        'activity' => 'This shows activity in this system. It is not a record of working time.',
        'capacity_now' => 'The room is today’s setting of each person. Past settings are not kept.',
        'company_wide' => 'This number exists for the whole organisation only. It cannot be cut by department.',
        'channel_without_rating' => 'Some channels cannot show a survey after the AI. Their conversations are missing here.',
        'band' => 'Only waits for which a time was shown are counted.',
        'one_day_late' => 'The last day is not complete yet: an operator has 24 hours to send a receipt.',
        'sla_clock' => 'The SLA clocks themselves decide what was kept. The report only counts their results.',
    ],
    'tier' => [
        'historical' => 'From the records. Usually up to a minute old.',
        'realtime' => 'Live. A close estimate of this moment.',
        'now' => 'The state at this moment.',
    ],
    'days' => ['all' => 'every day', 'closed' => 'closed all week', 1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'],

    'fault' => [
        'type_unknown' => 'This kind of panel does not exist.',
        'feed_takes_no_metric' => 'The alert feed shows alerts and takes no number.',
        'metric_missing' => 'Choose a number for this panel.',
        'too_many_metrics' => 'This kind of panel cannot show so many numbers.',
        'dimension_missing' => 'Choose what this panel is broken down by.',
        'too_many_dimensions' => 'This kind of panel cannot be broken down in so many ways.',
        'metric_broken' => 'The number “:metric” cannot be calculated right now.',
        'metric_unknown' => 'The number “:metric” is not in the dictionary any more.',
        'metric_deprecated' => '“:metric” was replaced. Use “:needs” instead.',
        'live_in_history' => '“:metric” is a live number. It cannot stand in a report about the past.',
        'dimension_not_allowed' => '“:metric” cannot be broken down by :dimension.',
        'no_hours' => '“:metric” is known for whole days only, so it cannot be shown by the hour.',
        'companions_missing' => '“:metric” is never shown alone. Add :needs.',
        'tiers_mixed' => 'Live numbers and numbers from the records cannot stand in one panel.',
        'units_mixed' => 'These numbers have different units and cannot share one axis.',
        'leaderboard_of_whom' => 'A leaderboard needs people or teams to rank.',
        'band_tone' => 'A colour band needs a limit and a meaning.',
        'filter_unknown' => 'This panel has a filter that does not exist any more.',
    ],

    'state' => [
        'needs_update' => 'This panel uses something that has changed. It needs an update.',
        'live' => 'This is a live number. Read it on the live floor.',
        'restricted' => 'Numbers about single people need the right to see them.',
        'no_scope' => 'You are not in any team or department yet, so there is nothing to count.',
        'company_only' => 'This number exists for the whole organisation only.',
        'unavailable' => 'This number cannot be cut in that way.',
        'error' => 'This number could not be loaded.',
    ],

    'refused' => [
        'individual_metrics' => 'Numbers about single people need the right to see them.',
        'no_scope' => 'You are not in any team or department yet, so there is nothing to show.',
        'company_wide' => 'This number exists for the whole organisation only.',
        'dimension' => 'This number cannot be cut in that way.',
        'live_tier' => 'This is a live number. It is not part of a report.',
    ],

    'dimension' => [
        'department' => 'department', 'queue' => 'queue', 'team' => 'team', 'agent' => 'agent', 'channel' => 'channel', 'language' => 'language',
        'priority' => 'priority', 'tag' => 'tag', 'policy' => 'SLA policy', 'stage' => 'promise', 'template' => 'template', 'gateway' => 'gateway',
        'country' => 'country', 'campaign' => 'campaign', 'connection' => 'business account', 'endpoint' => 'bot or widget', 'intent' => 'topic',
        'reason' => 'reason', 'score' => 'rating', 'source' => 'source', 'path' => 'way of escalation', 'step' => 'confidence', 'result' => 'what became of it',
        'kind' => 'kind', 'by' => 'who', 'article' => 'article', 'surface' => 'place', 'provider' => 'provider', 'macro' => 'macro', 'rule' => 'rule',
        'opened' => 'age', 'band' => 'promised wait', 'event' => 'occasion', 'permission' => 'right', 'status' => 'state', 'task' => 'task',
        'ended' => 'how it ended', 'how' => 'how it was used', 'line' => 'kind of line', 'currency' => 'currency',
        'weekday' => 'weekday', 'hour' => 'hour', 'moment' => 'hour',
    ],

    'value' => [
        'hidden_agent' => 'A person',
        'hidden_value' => 'Outside what you can see',
        'weekday' => [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'],
        'none' => [
            'department' => 'No department', 'queue' => 'No queue', 'team' => 'No team', 'agent' => 'Nobody', 'channel' => 'No channel',
            'language' => 'Language not known', 'priority' => 'No priority', 'tag' => 'No tag', 'intent' => 'Topic not known', 'country' => 'Country not known',
            'template' => 'No template', 'gateway' => 'No gateway', 'campaign' => 'No campaign', 'reason' => 'No reason given', 'connection' => 'No business account',
            'other' => 'Not known',
        ],
        'gone' => [
            'department' => 'Deleted department', 'queue' => 'Deleted queue', 'team' => 'Deleted team', 'agent' => 'Deleted account', 'policy' => 'Deleted policy',
            'template' => 'Deleted template', 'gateway' => 'Deleted gateway', 'campaign' => 'Deleted campaign', 'connection' => 'Removed business account',
            'endpoint' => 'Removed bot or widget', 'macro' => 'Deleted macro', 'rule' => 'Deleted rule', 'article' => 'Deleted article', 'other' => 'Deleted',
        ],
        'channel' => ['telegram' => 'Telegram', 'webchat' => 'Live Chat', 'email' => 'Email', 'sms' => 'SMS'],
        'priority' => ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'],
        'stage' => ['first_response' => 'First reply', 'next_response' => 'Next reply', 'resolution' => 'Resolution'],
        'by' => ['human' => 'People', 'ai' => 'AI', 'agent' => 'People', 'bot' => 'AI', 'system' => 'System', 'automation' => 'Automation', 'customer' => 'Customer'],
        'score' => ['1' => '1 · very bad', '2' => '2 · bad', '3' => '3 · fair', '4' => '4 · good', '5' => '5 · very good'],
        'source' => [
            'ai_handoff' => 'Handed over by the AI', 'agent' => 'Opened by a person', 'automation' => 'Automation', 'api' => 'API', 'offline_form' => 'Form outside hours',
            'telegram' => 'Telegram', 'webchat' => 'Live Chat', 'staff' => 'Added by staff', 'inbound_stop' => 'STOP by SMS',
        ],
        'path' => ['supervisor_review' => 'To a supervisor', 'department' => 'To a department', 'named' => 'To a named person'],
        'kind' => [
            'new_ticket' => 'New ticket', 'reopened' => 'Reopened', 'photo' => 'Picture', 'video' => 'Video', 'voice' => 'Voice message', 'audio' => 'Audio', 'document' => 'Document',
            'sticker' => 'Sticker', 'loads' => 'Shown', 'opens' => 'Opened', 'errors' => 'Error in the chat', 'mount_fail_csp' => 'Blocked by the website',
        ],
        'result' => ['resolved' => 'Solved', 'reopened' => 'Came back', 'handoff' => 'Handed over', 'discarded' => 'Suggestion not used', 'other' => 'Not known yet'],
        'step' => ['0' => '0–10%', '1' => '10–20%', '2' => '20–30%', '3' => '30–40%', '4' => '40–50%', '5' => '50–60%', '6' => '60–70%', '7' => '70–80%', '8' => '80–90%', '9' => '90–100%'],
        'ended' => ['resolved' => 'Solved by the AI', 'handoff' => 'Handed over', 'silent' => 'Customer went quiet'],
        'how' => ['view' => 'Opened by the customer', 'citation' => 'Given by the AI'],
        'line' => ['account' => 'Business account', 'bot' => 'Bot'],
        'band' => ['short' => 'We said “~5 min”', 'medium' => 'We said “~20 min”', 'long' => 'We said “over an hour”', 'unknown' => 'No time shown'],
        'surface' => ['chatbot' => 'Chatbot', 'copilot' => 'Help for agents', 'supervisor' => 'Supervisor', 'widget' => 'Widget', 'telegram' => 'Telegram', 'staff' => 'Staff'],
        'status' => ['healthy' => 'Working', 'degraded' => 'Slow or unstable', 'down' => 'Down'],
        'intent' => [
            'deposits' => 'Deposits', 'withdrawals' => 'Withdrawals', 'bonuses' => 'Bonuses', 'verification' => 'Verification', 'technical' => 'Technical problem',
            'betting_rules' => 'Betting rules', 'complaint' => 'Complaint', 'rg_risk' => 'Safer gambling', 'other' => 'Something else',
        ],
        'task' => [
            'classify_message' => 'Recognise the topic', 'chatbot_turn' => 'Answer a customer', 'draft_reply' => 'Draft a reply', 'improve_text' => 'Improve a text',
            'summarize_thread' => 'Summarise', 'translate' => 'Translate', 'transcribe_voice' => 'Write down a voice message', 'ocr_receipt' => 'Read a receipt',
            'generate_subject' => 'Write a subject', 'qa_prescore' => 'Check quality', 'daily_digest' => 'Daily digest', 'anomaly_scan' => 'Look for unusual patterns',
            'kb_draft_from_source' => 'Draft an article', 'kb_faq_variants' => 'Write questions for an article', 'kb_draft_from_conversations' => 'Draft an article from a chat', 'embed' => 'Search the knowledge base',
        ],
        'event' => [
            'ticket_created' => 'Ticket created', 'ticket_assigned' => 'Ticket assigned', 'ticket_updated' => 'Ticket updated', 'ticket_resolved' => 'Ticket resolved', 'ticket_closed' => 'Ticket closed',
            'security_notification' => 'Security notice', 'verification_code' => 'Verification code', 'service_announcement' => 'Announcement', 'window_reengagement' => 'Invitation back to Telegram',
            'offline_form_confirmation' => 'Form received', 'optout_confirmation' => 'Opt-out confirmed',
        ],
        'reason' => [
            // the AI hands over
            'low_confidence' => 'Not sure enough', 'customer_request' => 'Customer asked for a person', 'blocked_intent' => 'Topic is for people only', 'form_route' => 'A form was needed',
            'no_grounding' => 'Nothing in the knowledge base', 'message_limit' => 'Too many messages', 'post_resolution_loop' => 'Customer came back at once', 'invalid_action' => 'The AI gave no usable answer',
            'blocked_topic_persistence' => 'Customer kept to a blocked topic', 'unsupported_language' => 'Language not supported', 'provider_refusal' => 'Provider refused', 'rg_risk' => 'Safer gambling',
            'quota_exhausted' => 'Quota used up', 'degraded' => 'AI not available',
            // a message did not go out
            'blocked_by_user' => 'Customer blocked us', 'window_expired' => 'Reply window closed', 'invalid_content' => 'Content refused', 'connection_paused' => 'Line paused', 'delivery_unknown' => 'Nobody can say',
            'rate_limited' => 'Too many at once', 'network_error' => 'Network error', 'channel_unavailable' => 'Channel not available', 'credentials_unavailable' => 'Access data missing',
            // an SMS was held back or failed
            'feature_disabled' => 'SMS switched off', 'hold_all_sends' => 'Emergency stop', 'no_gateway' => 'No gateway', 'no_phone' => 'No phone number', 'opted_out' => 'Customer said no', 'blocked' => 'Customer blocked',
            'rg_flagged' => 'Protected customer', 'marketing_suppressed' => 'No advertising wanted', 'duplicate' => 'Sent already', 'quiet_hours' => 'Quiet hours', 'unknown_template_ref' => 'Template not found',
            'render_missing_variable' => 'A detail was missing', 'no_route' => 'No way to that country',
            // a wait ended, a clock stood still, a ticket was rescued
            'assigned' => 'A person got it', 'ended' => 'Ended while waiting', 'moved' => 'Moved to another queue', 'pending_customer' => 'Waiting for the customer', 'pending_internal' => 'Waiting inside the company',
            'channel_unreachable' => 'Customer cannot be reached', 'heartbeat_lost' => 'Connection lost', 'orphaned' => 'Person went quiet',
            // a sign-in failed
            'bad_credentials' => 'Wrong email or password', 'locked' => 'Account locked', 'suspended_tenant' => 'Organisation suspended', 'disabled_user' => 'Account switched off', 'ip_blocked' => 'Address blocked',
            '2fa_failed' => 'Wrong second factor', 'ambiguous_tenant' => 'More than one organisation',
            'unknown' => 'Not known',
        ],
    ],
];
