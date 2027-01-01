// The steps themselves. Each one knocks on the door of the document that owns it (Doc 07, Doc 11), so the rights, the
// refusals and the audit entries are the same as anywhere else; this file only knows the addresses.
import { DoorError, knock } from '../shell/doors';
import type { TicketRow } from './types';

type Reassigned = { record_id: string; old_assignee_id: string | null; new_assignee_id: string };

export const reassign = (ticketId: string, to: string): Promise<Reassigned> =>
    knock(`/inbox/t/${ticketId}/reassign`, { method: 'POST', body: { assignee_id: to } });

export const toQueue = (ticketId: string): Promise<unknown> =>
    knock(`/inbox/t/${ticketId}/unassign`, { method: 'POST', body: {} });

export const addNote = (ticket: TicketRow, body: string): Promise<unknown> =>
    knock(`/inbox/thread/${ticket.conversation_id}/note`, {
        method: 'POST',
        body: { body, idempotency_key: crypto.randomUUID() },
    });

export const pullIn = (
    queueId: string,
    body: { user_id: string; expires_at: string; reason: string },
): Promise<{ hint: string | null }> =>
    knock(`/inbox/queues/${queueId}/pull-in`, { method: 'POST', body });

export const endPullIn = (queueId: string, userId: string): Promise<unknown> =>
    knock(`/inbox/queues/${queueId}/pull-in/${userId}/end`, { method: 'POST', body: {} });

export const makeMember = (queueId: string, userId: string): Promise<unknown> =>
    knock(`/admin/organization/queues/${queueId}/members/add`, {
        method: 'POST',
        body: { user_id: userId },
    });

export const forceStatus = (userId: string, status: string): Promise<unknown> =>
    knock(`/inbox/status/${userId}/force`, { method: 'POST', body: { status } });

export const broadcast = (queueId: string, note: string): Promise<unknown> =>
    knock(`/inbox/queues/${queueId}/broadcast`, { method: 'POST', body: { note } });

/** The server's own words for a refusal; without any, a plain sentence. */
export function whyNot(error: unknown, plain: string): string {
    return error instanceof DoorError && error.message !== '' ? error.message : plain;
}
