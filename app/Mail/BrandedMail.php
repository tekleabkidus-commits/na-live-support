<?php

declare(strict_types=1);

namespace App\Mail;

use App\Domain\Branding\Emails\EmailFrame;
use App\Domain\Branding\Emails\EmailRenderer;
use App\Domain\Branding\Emails\RenderedEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Any email of the platform (Doc 02 FR-16, FS-02; Doc 16 T-02).
 *
 * QUEUED ON THE `mail` FAMILY, SIX TRIES. A provider that is down holds the message back and not
 * the request that asked for it: 1 minute, 5, 15, 1 hour, 3 hours, about nine hours of patience,
 * then the job fails where it is seen (ADR 0007).
 *
 * ENCRYPTED ON THE QUEUE (C-13, SEC-02): a link that signs somebody in and the address of a person
 * are in it, and a failed job is kept.
 *
 * WRITTEN AT DISPATCH. The words, the look and the sender are decided while the company is bound;
 * the worker knows no company. An email made without them (or by a release before this one) is laid
 * out in the platform's own look when it is sent.
 */
abstract class BrandedMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 6;

    public ?RenderedEmail $email = null;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 10800];
    }

    public function envelope(): Envelope
    {
        $email = $this->written();

        return new Envelope(
            from: $email->fromAddress === '' ? null : new Address($email->fromAddress, $email->fromName),
            subject: $email->subject,
        );
    }

    public function content(): Content
    {
        $email = $this->written();

        return $email->html === null
            ? new Content(text: 'mail.plain', with: ['body' => $email->text])
            : new Content(text: 'mail.plain', with: ['body' => $email->text], htmlString: $email->html);
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: string} which email, its values, and what the company calls the product */
    abstract protected function plan(): array;

    private function written(): RenderedEmail
    {
        [$key, $values, $product] = $this->plan();

        return $this->email ??= app(EmailRenderer::class)->render($key, $this->locale ?: app()->getLocale(), $values, EmailFrame::platform($product));
    }
}
