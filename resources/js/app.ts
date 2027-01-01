import './lib/historySteps'; // before Inertia: see there
import { createApp, h, type DefineComponent } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { createPinia } from 'pinia';
import StandingBanner from './Components/Standing/StandingBanner.vue';
import { watchStanding } from './lib/standing';
import { followLook } from './branding/look';
import type { Brand } from './Components/Branding/types';

// A page part that does not load: without its STYLESHEET the page still works, so it goes on and asks for
// the sheet once more, in place (never by a reload: that would lose what somebody is writing). Without a
// script it cannot start; then it says so instead of staying empty.
window.addEventListener('vite:preloadError', (event) => {
    const sheet = /^Unable to preload CSS for (.+)$/.exec(event.payload.message)?.[1];
    if (sheet !== undefined) {
        event.preventDefault();
        const again = document.createElement('link');
        again.rel = 'stylesheet';
        again.href = sheet;
        document.head.append(again);
        return;
    }
    const page = document.getElementById('app');
    if (page?.childElementCount === 0) page.textContent = document.body.dataset.loadFailed ?? '';
});

watchStanding();

void createInertiaApp({
    // The progress bar writes its style into the page, which the security policy allows only with this request's nonce.
    defaults: { nonce: document.getElementById('brand-look')?.nonce },
    resolve: (name) => {
        const pages = import.meta.glob<DefineComponent>('./Pages/**/*.vue');
        const page = pages[`./Pages/${name}.vue`];
        if (!page) {
            throw new Error(`Unknown Inertia page: ${name}`);
        }

        return page();
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => [h(StandingBanner), h(App, props)] })
            .use(plugin)
            .use(createPinia())
            .mount(el);
        followLook(props.initialPage.props.brand as Brand | null);
    },
});
