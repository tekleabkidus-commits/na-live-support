import { computed, signal } from '@preact/signals';
import type { ConfigEnvelope, HostFacts, Message, MessagesPage } from './types';

export type Tab = 'home' | 'messages' | 'help';
export type Boot = 'booting' | 'ready' | 'down';

export const frameKind = signal<'launcher' | 'panel'>(
    new URLSearchParams(location.search).get('frame') === 'launcher' ? 'launcher' : 'panel',
);
export const boot = signal<Boot>('booting');
export const open = signal(false);
export const tab = signal<Tab>('home');
export const config = signal<ConfigEnvelope | null>(null);
export const host = signal<HostFacts | null>(null);
export const visitorId = signal<string | null>(null);
export const language = signal<string>('en');
export const messages = signal<Message[]>([]);
export const conversationId = signal<string | null>(null);
export const earlierCursor = signal<string | null>(null); // 13c P-FOLD: the walk into history (null = nothing earlier)
export const loadingEarlier = signal(false);
export const earlierFailed = signal(false);
export const envelope = signal<MessagesPage['envelope']>({
    typing: false,
    queue: null,
    survey: null,
    blocked: false,
});
export const online = signal(navigator.onLine);
export const unread = signal(0);
/** I01: the widget's own notification question — opened ONLY after the first sent message. */
export const notifyPromptOpen = signal(false);
/** FR-06: the pre-chat gate — `pending` until answered/skipped; `done` once the first message may go. */
export const preChat = signal<'none' | 'pending' | 'done'>('none');
/** FR-14: the proactive rule currently shown (its id), or null. */
export const proactive = signal<{ id: string; text: string } | null>(null);
/** the Help tab's article to open (a shortcut or openHelp(slug)) */
export const helpArticle = signal<string | null>(null);
export const lastSeenId = signal<string | null>(null);
/** The HOST viewport (the loader's fact — this frame is 0×0 until it opens): the full sheet under 480 px (B10). */
export const hostViewport = signal<{ width: number; height: number } | null>(null);
export const sheet = computed(
    () => (hostViewport.value ? hostViewport.value.width : window.innerWidth) < 480,
);

/** §13 / EC-05: counts the openings after which the panel takes focus — not while a field of the host page has it. */
export const focusOnOpen = signal(0);

export const tabsShown = computed(() => {
    const c = config.value?.config.content.tabs;
    return c ? c.home || c.help : true; // B09: with Home and Help both off there is no tab bar
});

window.addEventListener('online', () => (online.value = true));
window.addEventListener('offline', () => (online.value = false));
