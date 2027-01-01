<?php

declare(strict_types=1);

namespace App\Http\Controllers\Widget;

use App\Domain\Auth\Widget\WidgetVisitor;
use App\Domain\Branding\Emails\Emails;
use App\Domain\Modules\ModuleGate;
use App\Domain\Translations\Languages;
use App\Domain\Webchat\Transcript\VisitorTranscript;
use App\Domain\Webchat\Visitor\VisitorConversation;
use App\Http\Controllers\Controller;
use App\Mail\WrittenMail;
use App\Models\Conversation;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Doc 13 SEC-06: the visitor's own chat, as a file or by email. `widget.transcript.mode` says which
 * of the two doors this company has; the other one is not there (404, C-10). What a line may hold is
 * VisitorTranscript's; how the email looks is Doc 16's template.
 */
final class WidgetTranscriptController extends Controller
{
    /** Anybody can type somebody else's address here, so an address gets few of these, whoever asks. */
    private const PER_ADDRESS_A_DAY = 3;

    /** An email is no archive: the last lines, and the first line of the email says so. */
    private const LINES = 200;

    public function __construct(
        private readonly VisitorConversation $conversations,
        private readonly VisitorTranscript $transcript,
        private readonly SettingsRepository $settings,
        private readonly RateLimiter $limiter,
        private readonly Languages $languages,
    ) {}

    public function show(Request $request): Response
    {
        [$conversation, $visitor] = $this->own($request, 'download');
        if (($wait = $this->tooOften('widget-transcript:'.$visitor->visitorId)) !== null) {
            return $this->later($wait);
        }

        $language = $this->language($request->query('language'));
        $lines = [VisitorTranscript::say($language, 'title'), VisitorTranscript::say($language, 'exported', ['at' => $this->transcript->now()]), VisitorTranscript::say($language, 'note'), ''];
        foreach ($this->transcript->lines($conversation, $language) as $line) {
            $lines[] = rtrim(sprintf('%s · %s · %s%s', $line['at'], $line['name'], $line['text'], $line['files'] === '' ? '' : ' '.$line['files']), ' ');
        }

        return new Response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="transcript-'.CarbonImmutable::now('UTC')->format('Ymd-Hi').'.txt"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function email(Request $request, Emails $emails, AuditLogger $audit, ModuleGate $gate): JsonResponse
    {
        [$conversation, $visitor] = $this->own($request, 'email');
        if ($gate->sendsHeld()) {
            // B6-S16: nothing leaves. It is said and not kept for later: the chat goes on, and so does what belongs in the email.
            return ProblemDetails::response(ErrorCode::MailUnavailable, 503, 'widget.transcript.held');
        }
        $address = is_string($request->input('email')) ? trim($request->input('email')) : '';
        if (Validator::make(['email' => $address], ['email' => ['required', 'email:rfc', 'max:254']])->fails()) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, 'widget.transcript.address_wrong');
        }
        $day = 'widget-transcript-to:'.hash('sha256', $visitor->tenantId.'|'.mb_strtolower($address));
        if (($wait = $this->tooOften('widget-transcript:'.$visitor->visitorId, $day)) !== null) {
            return $this->later($wait);
        }

        $language = $this->language($request->input('language'));
        $chat = [];
        foreach (array_slice($this->transcript->lines($conversation, $language), -self::LINES) as $line) {
            $chat[] = ['who' => $line['side'], 'name' => $line['name'], 'text' => trim($line['text'].' '.$line['files']), 'at' => $line['at']];
        }
        Mail::to($address)->queue(new WrittenMail($emails->make('transcript', $language, ['chat' => $chat])));
        // Where it went is not written down: the address was typed by a visitor and belongs to nobody we know.
        $audit->record('conversation.transcript_emailed', 'conversation', $conversation->identifier(), AuditActor::System, ['conversation_id' => $conversation->identifier(), 'lines' => count($chat), 'language' => $language]);

        return new JsonResponse(['sent' => true]);
    }

    /** @return array{0: Conversation, 1: WidgetVisitor} */
    private function own(Request $request, string $mode): array
    {
        $visitor = $request->user('widget');
        if ($this->settings->get('widget.transcript.mode') !== $mode || ! $visitor instanceof WidgetVisitor) {
            throw new NotFoundHttpException;
        }

        return [$this->conversations->find($this->conversations->widgetFor($request), $visitor) ?? throw new NotFoundHttpException, $visitor];
    }

    /** @return int|null seconds until it may be asked again */
    private function tooOften(string $visitor, ?string $address = null): ?int
    {
        $most = $this->settings->get('widget.transcript.rate_per_hour');
        $doors = [[$visitor, is_numeric($most) ? max(1, (int) $most) : 3, 3600]];
        if ($address !== null) {
            $doors[] = [$address, self::PER_ADDRESS_A_DAY, 86400];
        }
        foreach ($doors as [$key, $limit]) {
            if ($this->limiter->tooManyAttempts($key, $limit)) {
                return $this->limiter->availableIn($key);
            }
        }
        foreach ($doors as [$key, , $seconds]) {
            $this->limiter->hit($key, $seconds);
        }

        return null;
    }

    private function later(int $seconds): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::RateLimited, 429, 'widget.transcript.rate_limited', extra: ['retry_after_seconds' => $seconds]);
    }

    private function language(mixed $asked): string
    {
        return is_string($asked) && in_array($asked, $this->languages->forCustomers(), true) ? $asked : 'en';
    }
}
