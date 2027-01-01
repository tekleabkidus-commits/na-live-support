// What every part of the board shares: the picture, the clock, this person's rights, and the way to start a step.
import type { ComputedRef, InjectionKey, Ref } from 'vue';
import type { Floor, QueueRow, Step, TicketRow } from './types';

/** What is in the hand while dragging: one ticket, or "the next one of this queue". */
export type Dragging = { ticket: TicketRow } | { queue: QueueRow } | null;

export type Board = {
    floor: Ref<Floor | null>;
    now: ComputedRef<number>;
    can: Record<string, boolean>;
    userId: string;
    userName: string;
    /** The words of the routing record, as in the ticket's own timeline. */
    record: Record<string, string>;
    phone: Ref<boolean>;
    canDrag: boolean;
    dragging: Ref<Dragging>;
    start: (step: Step) => void;
    openQueue: (queueId: string) => void;
};

export const FLOOR: InjectionKey<Board> = Symbol('the live floor');
