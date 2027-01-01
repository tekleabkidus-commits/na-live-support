<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Doc 16 — sending mail from a company's own domain
|------------------------------------------------------------------------------
|
| Two facts of the platform's own mail service, which Doc 18 sets up. They say what a company has
| to put in its DNS. While they are empty no company's address can be verified, and every mail goes
| from the platform's address (MAIL_FROM_ADDRESS): an address is never called good by assumption.
|
*/
return [
    // The part of the SPF record that allows the platform's mail service, for example "spf.example.net".
    'spf_include' => env('MAIL_SENDER_SPF_INCLUDE', ''),

    // The name of the DKIM key the mail service signs with: it is looked for at <selector>._domainkey.<domain>.
    'dkim_selector' => env('MAIL_SENDER_DKIM_SELECTOR', ''),

    // Where a company points that name (a CNAME record), shown on the page as what to add.
    'dkim_target' => env('MAIL_SENDER_DKIM_TARGET', ''),
];
