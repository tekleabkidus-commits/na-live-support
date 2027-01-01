<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inbox;

use App\Domain\Conversations\Media\MediaStore;
use App\Domain\Inbox\ReadModels\ListReadModel;
use App\Http\Controllers\Controller;
use App\Models\TicketListItem;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\Scopes\ScopeSets;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The STAFF media door (Doc 07 FR-14's thread media; Doc 04 T-04's "signed
 * URLs TTL 10 min re-issued on demand").
 *
 * The thread answer names THIS door as each clean item's `url`; the signed
 * link itself is minted here, at the moment the agent opens the file — so a
 * thread left open for an hour never holds a dead link, and no long-lived
 * link to customer bytes ever sits in a page.
 *
 * WHAT IT REFUSES, all with the ONE 404 pattern (EC-01/C-10 — never an
 * existence oracle):
 *   - a message that does not exist, or belongs to another tenant (RLS);
 *   - a conversation outside the viewer's ticket scope (ScopeSets — the same
 *     constraint the thread door applies; BR-03's absence);
 *   - a deleted message (a tombstone ships presence, never content — Doc 04
 *     §8) and a quarantined one (FR-11: audit-only);
 *   - an index that is not there;
 *   - ANY item whose scan result is not `clean` (Doc 04 SEC-04: no download
 *     path for any role). The scan check is MediaStore::signedUrl's own — one
 *     guard, no second implementation.
 */
final class MediaController extends Controller
{
    /** Stored type → extension, for the download's file name only. */
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'image/heic' => 'heic', 'image/heif' => 'heif',
        'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/webm' => 'webm', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav',
        'video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'text/csv' => 'csv',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/zip' => 'zip',
    ];

    public function __construct(
        private readonly ScopeSets $scopes,
        private readonly MediaStore $store,
    ) {}

    public function show(Request $request, string $messageId, string $index): RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // The shape is checked HERE, not by a route pattern: a route pattern
        // answers its own 404 BEFORE the permission middleware runs, and a
        // caller without the permission must be refused first (Doc 03).
        if (! Str::isUuid($messageId) || preg_match('/^[0-9]{1,2}$/', $index) !== 1) {
            return $this->notFoundPattern();
        }
        $index = (int) $index;

        /** @var object{conversation_id: string, media: string|null}|null $row */
        $row = DB::table('messages')
            ->where('id', $messageId)
            ->where('quarantined', false)
            ->whereNull('deleted_at')
            ->first(['conversation_id', 'media']);

        if ($row === null || ! $this->inScope($user, $row->conversation_id)) {
            return $this->notFoundPattern();
        }

        /** @var array<int, mixed> $media */
        $media = is_string($row->media) ? (array) json_decode($row->media, true, 8) : [];
        $item = $media[$index] ?? null;
        if (! is_array($item) || ! is_string($item['storage_key'] ?? null)) {
            return $this->notFoundPattern();
        }

        // `?download=1` (the viewer's Download control): the link is signed as an
        // ATTACHMENT with a file name, so the browser saves it and the inbox
        // tab stays where it is. Without it the link is for showing in place.
        $downloadName = $request->boolean('download') ? $this->fileName($item, $messageId, $index) : null;

        try {
            $url = $this->store->signedUrl(
                $item['storage_key'],
                is_string($item['scan_status'] ?? null) ? $item['scan_status'] : 'pending',
                $downloadName,
            );
        } catch (DomainException) {
            // SEC-04 / SEC-02: not clean, or a key outside this tenant's
            // namespace — indistinguishable from missing.
            return $this->notFoundPattern();
        }

        // no-store: the redirect names a link that dies in minutes; a cached
        // copy of it would be a dead link served as a live one.
        return (new RedirectResponse($url, 302))
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * A file name the agent's computer can open: kind, a short message id, the
     * item's place, and an extension from the STORED TYPE — never from the
     * storage key (unknown types are stored as ".bin") and never from
     * customer-supplied text.
     *
     * @param  array<array-key, mixed>  $item
     */
    private function fileName(array $item, string $messageId, int $index): string
    {
        $kind = is_string($item['kind'] ?? null) && preg_match('/^[a-z]{1,16}$/', $item['kind']) === 1 ? $item['kind'] : 'file';
        $extension = self::EXTENSIONS[is_string($item['mime'] ?? null) ? strtolower($item['mime']) : ''] ?? 'bin';

        return sprintf('%s-%s-%d.%s', $kind, substr($messageId, 0, 8), $index + 1, $extension);
    }

    /** The thread door's scope rule, unchanged: the conversation's list rows through ScopeSets. */
    private function inScope(User $user, string $conversationId): bool
    {
        $query = TicketListItem::query()->where('conversation_id', $conversationId);
        $this->scopes->apply($query, 'tickets', $user, ListReadModel::columns());

        return $query->exists();
    }

    private function notFoundPattern(): JsonResponse
    {
        Log::info('inbox media 404-pattern served', [
            'metric' => 'security.cross_tenant_probe',
        ]);

        return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, 'not found');
    }
}
