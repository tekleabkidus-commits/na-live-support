// The files of a reply box (Doc 07 FR-18, ADR 0083), one box for each conversation.
//
// A file goes to the server as soon as it is chosen, and waits THERE until the reply is sent: a
// reload, another chat or another device loses none of it. What this page alone has is a file
// that could not be uploaded yet; it stays in the list, says why, and goes on when the
// connection is back. Kept outside the component: the box may leave the page during an upload.
import { reactive } from 'vue';
import { useInboxConnection } from '../stores/inbox/connection';
import { currentUserId, removeKept, sessionLost } from './offline';
import type { QueuedSend } from './sendQueue';

/** A file as a send names it. */
export type SentFile = { id: string; name: string };
export type ReplyFile = {
    key: string; // this page's own key: the same upload twice is one file
    id: string | null; // the server's, once it has the file
    name: string;
    bytes: number;
    kind: string;
    state: 'waiting' | 'uploading' | 'ready' | 'failed';
    progress: number; // 0–100
    /** Why it failed: a reason of the server, or 'offline' | 'no_answer'. */
    why: string | null;
};
type Box = {
    files: ReplyFile[];
    maxBytes: number | null; // null: not known yet; 0: the channel takes no files
    most: number;
    endings: string[];
};
type Wire = { id: string; key: string; name: string; kind: string; bytes: number };

/** These may go better the next time; the others never do. */
const PASSING = ['offline', 'no_answer', 'not_checked'];
const UPLOAD_LIMIT_MS = 180_000;

const boxes = reactive<Record<string, Box>>({});
const bytesOf = new Map<string, File>();
const running = new Map<string, XMLHttpRequest>();
const readyAt = new Map<string, number>();
// Sent, or taken away: an older answer of the server does not bring it back.
const gone = new Set<string>();
const takenAway = new Set<string>();

const door = (conversationId: string, id = ''): string =>
    `/inbox/thread/${conversationId}/files${id === '' ? '' : '/' + id}`;

function xsrf(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}

export function boxOf(conversationId: string): Box {
    boxes[conversationId] ??= { files: [], maxBytes: null, most: 10, endings: [] };
    return boxes[conversationId] as Box;
}
export const previewOf = (conversationId: string, file: ReplyFile): string | null =>
    file.kind === 'photo' && file.id !== null ? door(conversationId, file.id) : null;
export const mayTryAgain = (file: ReplyFile): boolean =>
    file.state === 'failed' && bytesOf.has(file.key) && PASSING.includes(file.why ?? '');
/** What a reply sent now would carry, in order. */
export const readyFiles = (conversationId: string): SentFile[] =>
    boxOf(conversationId).files.flatMap((file) =>
        file.state === 'ready' && file.id !== null ? [{ id: file.id, name: file.name }] : [],
    );
/** Why a reply cannot go yet: no file is left out of it without a word. */
export function holdsReply(conversationId: string): 'busy' | 'failed' | null {
    const states = boxOf(conversationId).files.map((file) => file.state);
    if (states.includes('failed')) return 'failed';
    return states.some((state) => state !== 'ready') ? 'busy' : null;
}
/** Files that only this page has: closing it would lose them. */
export const onlyHere = (conversationId: string): boolean =>
    boxOf(conversationId).files.some((file) => file.id === null && bytesOf.has(file.key));

/** Returns how many did not fit into one reply any more. */
export function addFiles(conversationId: string, files: File[]): number {
    const box = boxOf(conversationId);
    const room = Math.max(0, box.most - box.files.length);
    for (const file of files.slice(0, room)) {
        const key = crypto.randomUUID();
        // Before a single byte moves (B3-S06 G07).
        const why =
            box.maxBytes !== null && file.size > box.maxBytes
                ? 'too_large'
                : file.size === 0
                  ? 'unreadable'
                  : null;
        if (why === null) bytesOf.set(key, file);
        box.files.push({
            key,
            id: null,
            name: file.name,
            bytes: file.size,
            kind: file.type.startsWith('image/') ? 'photo' : 'document',
            state: why === null ? 'waiting' : 'failed',
            progress: 0,
            why,
        });
    }
    void pump(conversationId);
    return Math.max(0, files.length - room);
}

/** One after the other: they arrive in the order in which the agent has them. */
async function pump(conversationId: string): Promise<void> {
    if (running.has(conversationId)) return;
    const next = boxOf(conversationId).files.find((file) => file.state === 'waiting');
    const file = next === undefined ? undefined : bytesOf.get(next.key);
    if (next === undefined || file === undefined) return;

    next.state = 'uploading';
    next.progress = 0;
    const answer = await upload(conversationId, next, file);
    running.delete(conversationId);
    if (answer === 'canceled') {
        // It may have arrived all the same: the server is asked, and lets go of it.
        setTimeout(() => void refresh(conversationId), 1_500);
    } else if (typeof answer === 'string') {
        next.state = 'failed';
        next.why = answer;
        if (!PASSING.includes(answer)) bytesOf.delete(next.key);
    } else {
        Object.assign(next, answer, { state: 'ready', why: null, progress: 100 });
        bytesOf.delete(next.key);
        readyAt.set(answer.id, performance.now());
    }
    void pump(conversationId);
}

function upload(conversationId: string, item: ReplyFile, file: File): Promise<Wire | string> {
    return new Promise((resolve) => {
        const request = new XMLHttpRequest(); // fetch() tells no upload progress
        running.set(conversationId, request);
        request.open('POST', door(conversationId));
        request.setRequestHeader('Accept', 'application/json');
        request.setRequestHeader('X-XSRF-TOKEN', xsrf());
        request.timeout = UPLOAD_LIMIT_MS;
        request.upload.onprogress = (event) => {
            if (event.lengthComputable) {
                item.progress = Math.floor((event.loaded / event.total) * 100);
            }
        };
        request.onabort = () => resolve('canceled');
        request.onerror = () => resolve(navigator.onLine ? 'no_answer' : 'offline');
        request.ontimeout = () => resolve('no_answer');
        request.onload = () => {
            let body: Partial<Wire> & { code?: string; refusal_code?: string } = {};
            try {
                body = (JSON.parse(request.responseText) ?? {}) as typeof body;
            } catch {
                // a gateway's own page
            }
            const signedOut =
                [401, 419].includes(request.status) ||
                new URL(request.responseURL || location.href).pathname === '/login';
            if (signedOut || body.code === 'queued_send_owner_mismatch') sessionLost();
            if (request.status === 201 && typeof body.id === 'string') resolve(body as Wire);
            else if (typeof body.refusal_code === 'string') resolve(body.refusal_code);
            else if (request.status === 413) resolve('too_large');
            else if ([403, 404].includes(request.status)) resolve('not_allowed');
            else resolve('no_answer');
        };
        const form = new FormData();
        form.append('upload_key', item.key);
        if (currentUserId() !== '') form.append('queued_by', currentUserId());
        form.append('file', file, item.name);
        request.send(form);
    });
}

export function tryAgain(conversationId: string, file: ReplyFile): void {
    if (!mayTryAgain(file)) return;
    file.state = 'waiting';
    file.why = null;
    void pump(conversationId);
}
/** The connection is back: what waited for it goes on by itself. */
export function connectionIsBack(conversationId: string): void {
    for (const file of boxOf(conversationId).files) {
        if (file.why === 'offline' || file.why === 'no_answer') tryAgain(conversationId, file);
    }
}

/** The agent takes a file away; an upload that runs is stopped. */
export function removeFile(conversationId: string, file: ReplyFile): void {
    const box = boxOf(conversationId);
    box.files = box.files.filter((one) => one.key !== file.key);
    bytesOf.delete(file.key);
    takenAway.add(file.key);
    if (file.state === 'uploading') running.get(conversationId)?.abort();
    if (file.id !== null) void dropOnServer(conversationId, file.id);
}
export async function dropOnServer(conversationId: string, id: string): Promise<void> {
    gone.add(id);
    await fetch(door(conversationId, id), {
        method: 'DELETE',
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
    }).catch(() => undefined); // it goes with the next look, or after some days by itself
}

/** The agent deletes a kept text for good: its files go too, not back into the reply box. */
export async function discardKept(send: QueuedSend): Promise<void> {
    (send.files ?? []).forEach((file) => gone.add(file.id));
    await removeKept(send.id);
    for (const file of send.files ?? []) void dropOnServer(send.conversationId, file.id);
}

/** They are in a message now, or in one that waits to be sent. */
export function filesAreOut(conversationId: string, files: SentFile[]): void {
    const ids = files.map((file) => file.id);
    ids.forEach((id) => gone.add(id));
    const box = boxOf(conversationId);
    box.files = box.files.filter((file) => file.id === null || !ids.includes(file.id));
}
/** A kept reply comes back into its box, and its files with it. */
export async function filesComeBack(conversationId: string, files: SentFile[]): Promise<void> {
    files.forEach((file) => gone.delete(file.id));
    if (files.length > 0) await refresh(conversationId);
}

/**
 * What the server holds for this box. Quiet when there is no answer: the list stays as it is.
 * `refused`: the server said that a file of the last try is gone, and that nothing was sent.
 */
export async function refresh(conversationId: string, refused = false): Promise<void> {
    const askedAt = performance.now();
    const response = await fetch(door(conversationId), {
        headers: { Accept: 'application/json' },
    }).catch(() => null);
    if (response?.ok !== true) return;
    const answer = (await response.json().catch(() => null)) as {
        files: Wire[];
        max_bytes: number;
        most: number;
        endings: string[];
    } | null;
    if (answer === null || !Array.isArray(answer.files)) return;

    const connection = useInboxConnection();
    const box = boxOf(conversationId);
    box.maxBytes = answer.max_bytes;
    box.most = answer.most;
    box.endings = answer.endings;

    // A reply on the waiting list has its files; one without a clear answer keeps them here.
    const waiting = [...connection.queued, ...connection.kept]
        .filter((row) => row.conversationId === conversationId)
        .flatMap((row) => (row.files ?? []).map((file) => file.id));
    const series = connection.sendSeries[`${conversationId}|reply`];
    const tried = series?.attempted === true && !refused ? (series.files ?? []) : [];
    const there = new Set(answer.files.map((file) => file.id));
    box.files = box.files.filter(
        (file) =>
            file.id === null ||
            there.has(file.id) ||
            tried.includes(file.id) ||
            (readyAt.get(file.id) ?? 0) > askedAt,
    );

    const missing: ReplyFile[] = [];
    for (const file of answer.files) {
        if (takenAway.has(file.key)) {
            void dropOnServer(conversationId, file.id);
        } else if (
            !gone.has(file.id) &&
            !waiting.includes(file.id) &&
            !box.files.some((one) => one.key === file.key || one.id === file.id)
        ) {
            missing.push({ ...file, state: 'ready', progress: 100, why: null });
        }
    }
    box.files = [...missing, ...box.files];
}
