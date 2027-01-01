// Doc 01 FS-03: is the company in read-only mode? A page learns it from its props. A page that
// stays open all day learns it from the answers to its own requests: every staff answer says so
// in a header.
import { ref } from 'vue';

const HEADER = 'X-Read-Only';

/** What the last answer said; null = nothing since the page was drawn, so its props count. */
export const readOnlySeen = ref<boolean | null>(null);

let watching = false;

export function watchStanding(): void {
    if (watching) return;
    watching = true;
    const plain = window.fetch.bind(window);
    window.fetch = async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
        const response = await plain(input, init);
        const said = response.headers.get(HEADER);
        if (said !== null) readOnlySeen.value = said === '1';
        return response;
    };
}
