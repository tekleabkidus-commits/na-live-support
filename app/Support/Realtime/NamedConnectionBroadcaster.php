<?php

declare(strict_types=1);

namespace App\Support\Realtime;

use App\Domain\Auth\Widget\WidgetVisitor;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * The Reverb broadcaster, with one addition: a PRIVATE channel is authorized together with
 * who the connection belongs to, as presence channels always were.
 *
 * WHY (Doc 02 FR-12, Doc 07 SEC-01; read in Reverb 1.11.0's UsersTerminateController): to
 * close one user's connections it reads the user id of EVERY connection in the app. One
 * connection without an id makes it stop with a 500 — for everybody. Staff listen mostly on
 * private channels and website visitors only on private ones, so without this the close
 * never worked. The identity is signed, and Reverb verifies the signature.
 */
final class NamedConnectionBroadcaster extends PusherBroadcaster
{
    /**
     * @param  Request  $request
     * @param  mixed  $result
     */
    public function validAuthenticationResponse($request, $result): mixed
    {
        $channel = $request->input('channel_name');
        $socketId = $request->input('socket_id');
        if (! is_string($channel) || ! is_string($socketId) || ! str_starts_with($channel, 'private')) {
            return parent::validAuthenticationResponse($request, $result);
        }

        $user = $this->retrieveUser($request, $this->normalizeChannelName($channel));

        return $this->decodePusherResponse($request, $this->pusher->authorizeChannel($channel, $socketId, json_encode([
            'user_id' => $this->identify($user),
        ], JSON_THROW_ON_ERROR)));
    }

    /** A visitor is prefixed, so no visitor id can ever name a member of staff. */
    private function identify(mixed $user): string
    {
        if ($user instanceof WidgetVisitor) {
            return 'visitor:'.$user->visitorId;
        }
        $id = $user instanceof Authenticatable ? $user->getAuthIdentifier() : null;

        return is_scalar($id) ? (string) $id : '';
    }
}
