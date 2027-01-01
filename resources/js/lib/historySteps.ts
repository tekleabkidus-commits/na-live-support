// Steps in the history that belong to one page: a layer that Back closes (Doc 15 B5-F11). Inertia answers every step by
// drawing the whole page anew, which would throw away the report under the layer. Listeners on the window run in the order
// they were added, so this one has to stand before Inertia's: app.ts loads it first.
let own: ((event: PopStateEvent) => boolean) | null = null;

window.addEventListener('popstate', (event) => {
    if (own?.(event)) event.stopImmediatePropagation();
});

/** The page on screen says which steps are its own (it returns true for them). Call the result when the page goes. */
export function ownSteps(handler: (event: PopStateEvent) => boolean): () => void {
    own = handler;
    return () => {
        if (own === handler) own = null;
    };
}
