// Doc 02 FR-11/FR-13 seen from the page: has the server stopped answering this
// person because the session ended? One flag for the whole workspace, so the
// page shows ONE bar however many requests were refused.
import { ref } from 'vue';

export const signedOut = ref(false);

/**
 * True while the person's own "Sign out" is on its way to the server. The
 * session ends on the server BEFORE the answer arrives, and the page hears of
 * it at once (live feed, a refused poll). It must not reload itself then: the
 * sign-out still has to remove this person's work from the device (Doc 07
 * SEC-03) and open the sign-in page.
 */
export const signingOut = ref(false);

/**
 * True when an answer means "you are not signed in": 401, an expired page
 * token (419), or — what the web doors really do — a redirect that ended on
 * the sign-in page.
 */
export function isSignedOutAnswer(response: Response | null | undefined): boolean {
    if (!response) return false;
    if (response.status === 401 || response.status === 419) return true;
    if (!response.redirected) return false;
    try {
        return new URL(response.url, window.location.origin).pathname.startsWith('/login');
    } catch {
        return false;
    }
}

/** Records what one answer says about the session; returns true when it says "signed out". */
export function noteSessionAnswer(response: Response | null | undefined): boolean {
    if (isSignedOutAnswer(response)) {
        signedOut.value = true;
        return true;
    }
    if (response?.ok) signedOut.value = false; // signed in again in another tab
    return false;
}

/**
 * Doc 02 FR-11 (ruling of 2026-12-29): only a person's action is activity. A
 * read the page makes BY ITSELF — after a live event, on a timer — carries
 * this mark, and the server does not move the idle clock for it. A read the
 * person caused (a click, a search, opening a ticket) must NOT carry it.
 */
export const BACKGROUND_REQUEST: Readonly<Record<string, string>> = { 'X-Background-Request': '1' };

/**
 * The same ruling for every request nobody marked by hand: when the person
 * has not touched the page for a while, whatever the page asks, it asks by
 * itself — a side panel that reloads after a live event, a poll, a retry. A
 * click, a key, typed text or scrolling is the person; a request that follows
 * it within this time is theirs.
 */
const QUIET_AFTER_MS = 10_000;
// 'click' is in the list for people who press a button with no pointer and no
// key: a screen reader, voice control and switch access send only the click.
const INPUTS = ['pointerdown', 'keydown', 'click', 'input', 'wheel', 'touchmove'] as const;
let lastInputAt = 0;
let marking = false;

/** True while a request can still be the result of what the person just did. */
export function personActedLately(): boolean {
    return Date.now() - lastInputAt <= QUIET_AFTER_MS;
}

/** Installs the mark on this page's own-origin requests. Safe to call more than once. */
export function markRequestsNobodyCaused(): void {
    if (marking || typeof window === 'undefined') return;
    marking = true;
    lastInputAt = Date.now(); // opening the page was the person's action
    for (const type of INPUTS) {
        window.addEventListener(type, () => (lastInputAt = Date.now()), {
            capture: true,
            passive: true,
        });
    }

    const plain = window.fetch.bind(window);
    window.fetch = (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
        if (personActedLately()) return plain(input, init);
        const url = input instanceof Request ? input.url : String(input);
        let ours = false;
        try {
            ours = new URL(url, window.location.origin).origin === window.location.origin;
        } catch {
            ours = false;
        }
        if (!ours) return plain(input, init);
        const headers = new Headers(
            init?.headers ?? (input instanceof Request ? input.headers : undefined),
        );
        for (const [name, value] of Object.entries(BACKGROUND_REQUEST)) headers.set(name, value);
        return plain(input, { ...init, headers });
    };
}
