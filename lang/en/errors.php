<?php

declare(strict_types=1);

/* The page that stands there when there is no page (Doc 16 FR-01): what happened, and what to do now. */
return [
    'code' => 'Code :code',
    '403' => ['title' => 'You cannot open this page', 'body' => 'Your account has no right to see it. Ask an admin of your company if you need it for your work.', 'action' => 'Go to the start page'],
    '404' => ['title' => 'There is no page here', 'body' => 'The address may be old, or a letter in it is wrong.', 'action' => 'Go to the start page'],
    '419' => ['title' => 'This page was open too long', 'body' => 'For your safety it does not work any more. Sign in again and go on where you were.', 'action' => 'Sign in again'],
    '429' => ['title' => 'That was a lot at once', 'body' => 'Wait a minute and try again.', 'action' => 'Go to the start page'],
    '500' => ['title' => 'Something went wrong on our side', 'body' => 'It is written down and will be looked at. Nothing you did caused it. Try again in a moment.', 'action' => 'Go to the start page'],
    '503' => ['title' => 'We will be back in a moment', 'body' => 'The system is being updated. Messages from customers are kept and will be there when you return.', 'action' => 'Try again'],
];
