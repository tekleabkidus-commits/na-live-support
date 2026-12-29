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
