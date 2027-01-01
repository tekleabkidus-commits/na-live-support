<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Branding\Assets\BrandAssets;
use App\Domain\Branding\BrandingDesk;
use App\Domain\Branding\BrandingRefused;
use App\Domain\Branding\Emails\EmailPins;
use App\Domain\Branding\Emails\Emails;
use App\Domain\Branding\Emails\EmailTemplates;
use App\Domain\Branding\Senders\SenderDomains;
use App\Domain\Branding\ThemeStore;
use App\Domain\Translations\Languages;
use App\Mail\WrittenMail;
use App\Support\Values\Scalar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/** Doc 16 §4.1: the parts of a look that are more than a field: pictures, emails and senders. */
final class BrandPartsController extends SettingsScreens
{
    /** A test email in a minute, and re-reads of DNS: both leave this system. */
    private const PER_MINUTE = 6;

    /** The public address of a picture (a mail program, a website, the sign-in page). What it answers never changes. */
    public function picture(BrandAssets $assets, string $id, string $size = ''): Response
    {
        $found = $assets->read($id, $size);
        abort_if($found === null, 404);

        return new Response($found['bytes'], 200, [
            'Content-Type' => $found['mime'], 'Cache-Control' => 'public, max-age=31536000, immutable', 'Cross-Origin-Resource-Policy' => 'cross-origin',
            'Content-Disposition' => 'inline; filename="logo"', 'X-Content-Type-Options' => 'nosniff',
            // Opened by itself a drawing is a document. This one may not do anything (SEC-06).
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);
    }

    public function upload(Request $request, BrandAssets $assets, string $kind): JsonResponse
    {
        abort_unless(in_array($kind, ['logo_light', 'logo_dark', 'favicon', 'login_background'], true), 404);
        $file = $request->file('file');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            $said = new BrandingRefused('asset_lost', status: 422);

            return $this->refused($said->reason, $said->sentence(), status: 422);
        }
        try {
            return new JsonResponse(['asset' => $assets->take($kind, $file, $this->person($request)->identifier())], 201);
        } catch (BrandingRefused $refused) {
            return $this->refused($refused->reason, $refused->sentence(), status: $refused->status);
        }
    }

    /** A drawing as pixels, for mail programs: made by the browser that sent it. */
    public function pixels(Request $request, BrandAssets $assets, string $id): JsonResponse
    {
        abort_if($assets->describe([$id]) === [], 404);
        $file = $request->file('file');

        $taken = $file instanceof UploadedFile && $file->isValid() && $assets->takePixels($id, $file, $this->person($request)->identifier());
        if (! $taken) {
            $this->nothingChanged($request);
        }

        return new JsonResponse(['taken' => $taken]);
    }

    public function email(Request $request, Emails $emails, ThemeStore $themes, Languages $languages, string $template): JsonResponse
    {
        [$key, $language] = $this->which($request, $languages, $template);
        $version = $request->query('version');
        $look = is_numeric($version) ? $themes->version((int) $version) : ($themes->draft() ?? $themes->live()['payload']);
        abort_if($look === null, 404);
        $email = $emails->look($key, $language, EmailTemplates::sample($key, $language), $look);
        [$address, $name] = $emails->sender($look, EmailTemplates::get($key)['sender']);

        return new JsonResponse(['subject' => $email->subject, 'html' => $email->html, 'text' => $email->text, 'from' => $name.' <'.$address.'>']);
    }

    /** N03: to the person's own address and no other, in the look of the draft. */
    public function test(Request $request, Emails $emails, ThemeStore $themes, Languages $languages, string $template): JsonResponse
    {
        [$key, $language] = $this->which($request, $languages, $template);
        $person = $this->person($request);
        if (! RateLimiter::attempt('brand-test:'.$person->identifier(), self::PER_MINUTE, static fn (): bool => true)) {
            return $this->refused('slow_down', (string) __('branding.refusal.slow_down'), status: 429);
        }
        $address = Scalar::text($person->getAttribute('email'));
        $email = $emails->look($key, $language, EmailTemplates::sample($key, $language), $themes->draft() ?? $themes->live()['payload']);
        Mail::to($address)->send(new WrittenMail($email));

        return new JsonResponse(['message' => (string) __('branding.emails.sent', ['address' => $address])]);
    }

    public function hold(Request $request, EmailPins $pins, BrandingDesk $pages, string $template): JsonResponse
    {
        abort_unless(isset(EmailTemplates::ALL[$template]), 404);
        $input = $this->read($request, ['version' => ['required', 'integer'], 'reason' => ['sometimes', 'nullable', 'string', 'max:300']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        try {
            $pins->hold($template, is_numeric($input['version']) ? (int) $input['version'] : 0, self::text($input['reason'] ?? null), $this->person($request));
        } catch (BrandingRefused $refused) {
            return $this->refused($refused->reason, $refused->sentence(), status: $refused->status);
        }

        return new JsonResponse(['emails' => $pages->page('emails', $this->person($request))['emails'] ?? []]);
    }

    public function release(Request $request, EmailPins $pins, BrandingDesk $pages, string $template): JsonResponse
    {
        abort_unless(isset(EmailTemplates::ALL[$template]), 404);
        if (! $pins->release($template, $this->person($request))) {
            $this->nothingChanged($request);
        }

        return new JsonResponse(['emails' => $pages->page('emails', $this->person($request))['emails'] ?? []]);
    }

    /** P05: reads DNS once more. There is no way in here to say what it should have found (SEC-03). */
    public function recheck(Request $request, SenderDomains $domains, BrandingDesk $pages): JsonResponse
    {
        $person = $this->person($request);
        if (! RateLimiter::attempt('brand-dns:'.$person->identifier(), self::PER_MINUTE, static fn (): bool => true)) {
            $this->nothingChanged($request);

            return $this->refused('slow_down', (string) __('branding.refusal.slow_down'), status: 429);
        }
        if ($domains->observe(actorId: $person->identifier()) === 0) {
            $this->nothingChanged($request);
        }

        return new JsonResponse(['senders' => $pages->page('senders', $person)['senders'] ?? []] + $pages->draft($person));
    }

    /** @return array{0: string, 1: string} */
    private function which(Request $request, Languages $languages, string $template): array
    {
        abort_unless(isset(EmailTemplates::ALL[$template]), 404);
        $language = $request->input('language', $languages->default());

        return [$template, is_string($language) && in_array($language, $languages->enabled(), true) ? $language : $languages->default()];
    }
}
