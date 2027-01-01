// A new look while people work (Doc 16 EC-01, NFR-01; B7-S18 R06). The open page asks for it, changes its
// colors in place and says so. Nothing is loaded again: a half-written reply, an open window and a
// running upload stay as they are.
import { createApp, h, reactive } from 'vue';
import LookNotes from '../Components/Branding/LookNotes.vue';
import type { Brand } from '../Components/Branding/types';

const EVERY = 45_000;

export function followLook(brand: Brand | null): void {
    // Nobody signed in, or this session looks at the draft: there is nothing to follow.
    if (!brand?.swap) return;
    const notes = reactive({ swap: '', ok: brand.swap.ok, away: brand.away });
    const home = document.createElement('div');
    document.body.append(home);
    createApp({
        render: () =>
            h(LookNotes, {
                ...notes,
                onOk: () => {
                    notes.swap = '';
                },
            }),
    }).mount(home);
    if (brand.preview) return;

    let version = brand.version;
    const look = async (): Promise<void> => {
        if (document.hidden) return;
        try {
            const r = await fetch(`/brand/now?version=${version}`, {
                headers: { Accept: 'application/json' },
            });
            if (!r.ok) return;
            const fresh = (await r.json()) as { version: number; css?: string; text?: string };
            if (fresh.version === version || fresh.css === undefined) return;
            version = fresh.version;
            const sheet = document.getElementById('brand-look');
            // The editor keeps the platform's colors; its sheet is empty and stays so.
            if (sheet && sheet.textContent !== '') sheet.textContent = fresh.css;
            window.dispatchEvent(new CustomEvent('brand:swapped'));
            notes.swap = fresh.text ?? '';
        } catch {
            // Offline: the page has other signs for that, and asks again by itself.
        }
    };
    setInterval(() => void look(), EVERY);
    document.addEventListener('visibilitychange', () => void look());
}
