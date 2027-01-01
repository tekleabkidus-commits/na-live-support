<?php

declare(strict_types=1);

/*
| Doc 16 T-05, AC-06, REC-05: a notice reaches a person through NotificationGate and through nothing else.
| A module that writes into the bell or mails the team by itself fails here, before anybody is disturbed.
*/

/** @return array<string, string> path => source of the application */
function sourcesOfTheApp(): array
{
    $sources = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $sources[substr($file->getPathname(), strlen(dirname(__DIR__, 2)) + 1)] = (string) file_get_contents($file->getPathname());
        }
    }

    return $sources;
}

it('has one writer of the bell and one of what goes out to the team', function (): void {
    $writes = static fn (string $table): array => array_keys(array_filter(sourcesOfTheApp(), static fn (string $code): bool => preg_match("/table\('{$table}'\)\s*->\s*(insert|upsert)/", $code) === 1));
    expect($writes('inbox_notifications'))->toBe(['app/Domain/Notifications/NotificationGate.php'])
        ->and($writes('notification_deliveries'))->toBe(['app/Domain/Notifications/NotificationGate.php']);
});

it('knows every place that mails somebody without asking what they want, and why', function (): void {
    // The platform's own alarms go to the operator's address and to no person of a company (Doc 18).
    $senders = array_keys(array_filter(array_diff_key(sourcesOfTheApp(), array_flip(['app/Console/Commands/OpsDoctor.php', 'app/Support/Operations/AlertMail.php', 'app/Support/Operations/Limits.php', 'app/Support/Operations/ServiceChecks.php'])), static fn (string $code): bool => str_contains($code, 'Mail::') || preg_match('/->mailer\b|MailManager/', $code) === 1));
    sort($senders);
    expect($senders)->toBe([
        'app/Domain/Auth/Devices/NewDeviceNotice.php',        // a new device: nobody can switch this off (Doc 02 T-03)
        'app/Domain/Auth/Password/InvitationIssuer.php',      // somebody who has no account yet
        'app/Domain/Auth/Password/ResetRequestHandler.php',   // asked for by the person
        'app/Domain/Notifications/Ways/ByEmail.php',          // behind the gate
        'app/Http/Controllers/Settings/BrandPartsController.php', // a test mail to the person who pressed
        'app/Http/Controllers/Widget/WidgetTranscriptController.php', // a visitor's own chat
    ]);
});
