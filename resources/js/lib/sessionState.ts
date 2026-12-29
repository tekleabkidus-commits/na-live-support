// Doc 02 FR-11/FR-13 seen from the page: has the server stopped answering this
// person because the session ended? One flag for the whole workspace, so the
// page shows ONE bar however many requests were refused.
import { ref } from 'vue';

export const signedOut = ref(false);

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
 * Ask the server, without counting as activity, whether this page is still
 * signed in — used when the live connection was cut, which is what the server
 * does to a session it has just ended (idle limit, forced sign-out).
 */
export async function checkStillSignedIn(): Promise<void> {
    const response = await fetch('/inbox/status', {
        headers: { Accept: 'application/json', ...BACKGROUND_REQUEST },
    }).catch(() => null);
    noteSessionAnswer(response);
}
