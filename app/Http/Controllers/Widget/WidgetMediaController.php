<?php

declare(strict_types=1);

namespace App\Http\Controllers\Widget;

use App\Domain\Auth\Widget\WidgetVisitor;
use App\Domain\Webchat\Media\WidgetIntake;
use App\Domain\Webchat\Visitor\VisitorConversation;
use App\Http\Controllers\Controller;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Doc 13 FR-16 / T-03 amendment — `POST media` (the intake) and `GET media/{message}/{index}`
 * (the same-origin read of a CLEAN item). Both visitor-authenticated; the cap is
 * refused BEFORE any byte is stored (EC-08); a foreign or unscanned item is a 404.
 */
final class WidgetMediaController extends Controller
{
    public function __construct(
        private readonly WidgetIntake $intake,
        private readonly VisitorConversation $conversations,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $visitor = $this->visitor($request);
        $widget = $this->conversations->widgetFor($request);
        $file = $request->file('file');
        if (! $file instanceof \Illuminate\Http\UploadedFile || ! $file->isValid()) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, 'widget.form.invalid_file');
        }
        $cap = $this->intake->capBytes();
        if ((int) $file->getSize() > $cap) {
            // EC-08: the friendly limit, stated in MB, before a byte moves
            return ProblemDetails::response(ErrorCode::ValidationFailed, 413, 'widget.upload.too_large', ['max_mb' => [(string) intdiv($cap, 1024 * 1024)]]);
        }
        try {
            return new JsonResponse($this->intake->store($widget, $visitor, $file), 201);
        } catch (InvalidArgumentException $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, $e->getMessage() === 'too_large' ? 413 : 422, 'widget.upload.'.$e->getMessage());
        }
    }

    public function show(Request $request, string $messageId, int $index): Response
    {
        $visitor = $this->visitor($request);
        $widget = $this->conversations->widgetFor($request);
        $opened = $this->intake->open($widget, $visitor, $messageId, $index);
        if ($opened === null) {
            throw new NotFoundHttpException;
        }
        $stream = $opened['stream'];
        // Doc 04 SEC-01: a picture, a video and a sound are shown; every other file is saved, under its own name.
        $shown = preg_match('#^(image/(?!svg)|video/|audio/)#', $opened['mime']) === 1;
        $name = $opened['name'] ?? 'file';
        $part = self::part($request->headers->get('Range'), $opened['bytes']);
        [$from, $length] = $part ?? [0, $opened['bytes']];

        return new StreamedResponse(function () use ($stream, $from, $length): void {
            // The store's stream cannot jump: what comes before the part is read and dropped.
            for ($skip = $from; $skip > 0 && ! feof($stream);) {
                $skip -= strlen((string) fread($stream, min($skip, 65536)));
            }
            while ($length > 0 && ! feof($stream)) {
                $chunk = (string) fread($stream, min($length, 65536));
                $length -= strlen($chunk);
                echo $chunk;
            }
            fclose($stream);
        }, $part === null ? 200 : 206, array_filter([
            'Content-Type' => $opened['mime'],
            'Content-Length' => (string) $length,
            'Content-Range' => $part === null ? null : sprintf('bytes %d-%d/%d', $from, $from + $length - 1, $opened['bytes']),
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => $shown ? null : HeaderUtils::makeDisposition('attachment', $name, (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $name)),
        ], static fn (?string $value): bool => $value !== null));
    }

    /**
     * One part of the file, asked for with `Range` — a player jumps with it, and Safari plays nothing without it.
     * Anything else than one part inside the file is answered with the whole file.
     *
     * @return array{0: int, 1: int}|null where it begins and how long it is
     */
    private static function part(?string $range, int $bytes): ?array
    {
        if ($range === null || preg_match('/^bytes=(\d{0,12})-(\d{0,12})$/', $range, $m) !== 1 || $m[1].$m[2] === '') {
            return null;
        }
        $from = $m[1] === '' ? max(0, $bytes - (int) $m[2]) : (int) $m[1];
        $to = $m[1] === '' || $m[2] === '' ? $bytes - 1 : min((int) $m[2], $bytes - 1);

        return $from > $to ? null : [$from, $to - $from + 1];
    }

    private function visitor(Request $request): WidgetVisitor
    {
        $principal = $request->user('widget');
        if (! $principal instanceof WidgetVisitor) {
            throw new NotFoundHttpException;
        }

        return $principal;
    }
}
