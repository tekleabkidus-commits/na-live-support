<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Doc 15 FR-17 (P15-19): "your report is ready". A link and no number: the file opens under the reader's own sign-in.
 * Queue, retries and language as InvitationMail.
 */
final class ReportReadyMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 6;

    public function __construct(public readonly string $link, public readonly string $name, public readonly string $workspace, public readonly ?string $until)
    {
        $this->onQueue('mail');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 10800];
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: (string) __('reports_exports.mail.subject', ['name' => $this->name]));
    }

    public function content(): Content
    {
        return new Content(view: 'reports.mail-ready', with: ['link' => $this->link, 'name' => $this->name, 'workspace' => $this->workspace, 'until' => $this->until]);
    }
}
