// Change or take back a reply that was sent (Doc 04 FR-22, B12-S02, ADR 0084). The server decides again.
import { sessionLost } from './offline';

/** What the thread says of a sent reply: null = allowed, otherwise the reason why not. */
export type Revision = { edit: string | null; delete: string | null; seconds_left: number | null };

/** null: it is done. Otherwise the reason, a key of the page's sentences ('revision_' + reason). */
export async function reviseMessage(
    conversationId: string,
    messageId: string,
    body: string | null, // null: delete it for everyone
): Promise<string | null> {
    const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    const response = await fetch(`/inbox/thread/${conversationId}/messages/${messageId}`, {
        method: body === null ? 'DELETE' : 'PATCH',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': xsrf?.[1] ? decodeURIComponent(xsrf[1]) : '',
        },
        ...(body === null ? {} : { body: JSON.stringify({ body }) }),
    }).catch(() => null);
    if (response === null) return navigator.onLine ? 'no_answer' : 'offline';
    if ([401, 419].includes(response.status)) {
        sessionLost();
        return 'offline';
    }
    const answer = (await response.json().catch(() => ({}))) as {
        message_id?: string;
        refusal_code?: string;
    };
    if (response.ok && answer.message_id === messageId) return null;
    if (typeof answer.refusal_code === 'string') return answer.refusal_code;
    if ([403, 404].includes(response.status)) return 'not_allowed';
    return response.status === 422 ? 'too_long' : 'no_answer';
}
