<script setup lang="ts">
// B6-S11: the chrome of every settings page. Top bar with the search over all keys (⌘K) and the
// stop button, the groups on the left, the page in the middle. The menu comes from the server
// with the rows this person may open. Under 768 px the page reads and does not edit (Doc 16 §9),
// unless the page says it is one that works on a phone.
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import HouseMark from '../Branding/HouseMark.vue';
import StopButton from '../Backoffice/StopButton.vue';
import { ask, choice, text, useWide, type Texts } from './screens';

export interface MenuRow {
    group: string;
    label: string;
    href: string;
    away: boolean;
}
interface Hit {
    key: string;
    label: string;
    help: string;
    href: string;
    said?: string;
    provenance?: string | null;
    floor?: string | null;
    modified?: boolean;
    place?: boolean;
}

const props = withDefaults(
    defineProps<{
        shell: Texts;
        menu: MenuRow[];
        active: string;
        title: string;
        sub?: string;
        chip?: string;
        /** The page works on a phone (switches, stops), so no notice stands over it. */
        phone?: boolean;
        narrowTitle?: string;
        narrowBody?: string;
        full?: boolean;
    }>(),
    { sub: '', chip: '', phone: false, narrowTitle: '', narrowBody: '', full: false },
);
const s = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.shell, path, vars);
const wide = useWide();
const open = ref(false);

/** Somebody who may open only their own page has nothing to look for. */
const searchable = computed(() => props.menu.length > 1);

const query = ref('');
const field = ref<HTMLInputElement | null>(null);
const found = ref<{
    found: number;
    groups: { group: string; label: string; href: string; rows: Hit[] }[];
} | null>(null);
const problem = ref('');
let timer: ReturnType<typeof setTimeout> | undefined;
let turn = 0;

function typed(): void {
    clearTimeout(timer);
    timer = setTimeout(look, 180);
}
async function look(): Promise<void> {
    const q = query.value.trim();
    const mine = ++turn;
    if (q === '') {
        found.value = null;
        return;
    }
    const r = await ask(props.shell, 'GET', '/admin/settings/search?q=' + encodeURIComponent(q));
    if (mine !== turn) return; // a later letter already asked again
    problem.value = r.problem;
    if (r.ok) found.value = r.json as unknown as typeof found.value;
}
function close(): void {
    query.value = '';
    found.value = null;
    problem.value = '';
}
async function key(e: KeyboardEvent): Promise<void> {
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        await nextTick();
        field.value?.focus();
        field.value?.select();
    } else if (e.key === 'Escape' && (query.value !== '' || open.value)) {
        close();
        open.value = false;
    }
}
onMounted(() => window.addEventListener('keydown', key));
onBeforeUnmount(() => {
    window.removeEventListener('keydown', key);
    clearTimeout(timer);
});
const summary = computed(() =>
    found.value
        ? choice(s('search_found'), found.value.found, { groups: found.value.groups.length })
        : '',
);
</script>

<template>
    <div class="set" data-testid="settings-shell">
        <header class="set-top">
            <button
                type="button"
                class="set-burger"
                :aria-label="open ? s('close_nav') : s('open_nav')"
                :aria-expanded="open"
                aria-controls="set-nav"
                data-testid="settings-burger"
                @click="open = !open"
            >
                ☰
            </button>
            <a href="/" class="set-back">{{ s('backoffice') }}</a>
            <HouseMark class="set-mark" :fallback="s('title')" />
            <div v-if="searchable" class="set-search" role="search">
                <span aria-hidden="true">⌕</span>
                <input
                    ref="field"
                    v-model="query"
                    type="search"
                    :placeholder="s('search_placeholder')"
                    :aria-label="s('search_label')"
                    data-testid="settings-search"
                    @input="typed"
                    @keydown.enter.prevent="look"
                />
                <kbd>{{ query ? 'esc' : s('search_hint') }}</kbd>
            </div>
            <StopButton class="set-stop" />
        </header>
        <div class="set-body">
            <nav id="set-nav" class="set-nav" :class="{ open }" :aria-label="s('nav_label')">
                <p class="set-nav-h">{{ s('title') }}</p>
                <a
                    v-for="row in menu"
                    :key="row.group"
                    :href="row.href"
                    :class="{ on: row.group === active }"
                    :aria-current="row.group === active ? 'page' : undefined"
                    :data-testid="'settings-nav-' + row.group"
                    >{{ row.label
                    }}<span v-if="row.away" :aria-label="s('own_editor')" role="img"> ↗</span></a
                >
            </nav>
            <main class="set-main" :class="{ full }">
                <section
                    v-if="found || problem"
                    class="set-found"
                    aria-live="polite"
                    data-testid="settings-found"
                >
                    <p v-if="problem" class="set-bad" role="alert">{{ problem }}</p>
                    <template v-if="found">
                        <div class="set-found-h">
                            <h1>
                                {{ s('search_title', { query: query.trim(), found: summary }) }}
                            </h1>
                            <span class="set-muted">{{ s('search_how') }}</span>
                            <button
                                type="button"
                                class="set-btn sm"
                                data-testid="settings-search-close"
                                @click="close"
                            >
                                {{ s('search_close') }}
                            </button>
                        </div>
                        <p v-if="found.found === 0" class="set-card pad">
                            {{ s('search_none', { query: query.trim() }) }}
                        </p>
                        <div
                            v-for="g in found.groups"
                            :key="g.group"
                            class="set-card"
                            :data-testid="'found-' + g.group"
                        >
                            <a class="set-card-h" :href="g.href">{{ g.label }}</a>
                            <a v-for="r in g.rows" :key="r.key" class="set-hit" :href="r.href">
                                <span class="set-hit-l"
                                    ><b>{{ r.label }}</b>
                                    <span v-if="r.floor" class="set-chip"
                                        >🔒 {{ r.floor }}</span
                                    ></span
                                >
                                <code>{{ r.key }}</code>
                                <span v-if="r.help" class="set-help">{{ r.help }}</span>
                                <span v-if="r.said" class="set-hit-v">{{ r.said }}</span>
                            </a>
                        </div>
                        <p class="set-muted">{{ s('search_note') }}</p>
                    </template>
                </section>
                <template v-else>
                    <div class="set-ph">
                        <div>
                            <p class="set-crumb">{{ s('title') }}</p>
                            <h1>
                                {{ title }} <span v-if="chip" class="set-chip">{{ chip }}</span>
                            </h1>
                            <p v-if="sub" class="set-sub">{{ sub }}</p>
                        </div>
                        <div class="set-acts"><slot name="actions" /></div>
                    </div>
                    <p
                        v-if="!wide && !phone"
                        class="set-narrow"
                        role="note"
                        data-testid="settings-narrow"
                    >
                        <span aria-hidden="true">🔒</span>
                        <span
                            ><b>{{ narrowTitle || s('narrow_title') }}</b
                            ><br />{{ narrowBody || s('narrow_body') }}</span
                        >
                    </p>
                    <slot />
                </template>
            </main>
        </div>
    </div>
</template>

<style>
.set {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    background: var(--ds-page-bg);
    color: var(--ds-text-primary);
    font-size: 13px;
    line-height: 1.5;
}
.set :focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 2px;
}
.set-top {
    height: 52px;
    flex: none;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 16px;
    background: var(--ds-panel-bg);
    border-block-end: 1px solid var(--ds-border);
}
.set-back {
    font-weight: 600;
    font-size: 12.5px;
    color: var(--ds-text-primary);
    text-decoration: none;
    white-space: nowrap;
}
.set-burger {
    display: none;
    width: 44px;
    height: 44px;
    margin-inline-start: -10px;
    border: 0;
    background: none;
    color: inherit;
    font-size: 18px;
}
.set-search {
    display: flex;
    align-items: center;
    gap: 6px;
    flex: 1;
    max-width: 420px;
    height: 34px;
    padding: 0 10px;
    border: 1px solid var(--ds-border);
    border-radius: 8px;
    background: var(--ds-panel-soft);
    color: var(--ds-text-muted);
}
.set-search:focus-within {
    outline: 2px solid var(--ds-focus-ring);
}
.set-search input {
    flex: 1;
    min-width: 0;
    border: 0;
    outline: none !important;
    background: none;
    color: var(--ds-text-primary);
    font: inherit;
}
.set-search kbd {
    font-size: 10px;
    border: 1px solid var(--ds-border);
    border-radius: 4px;
    padding: 0 4px;
}
.set-stop {
    margin-inline-start: auto;
}
.set-body {
    display: flex;
    flex: 1;
    min-height: 0;
}
.set-nav {
    width: 212px;
    flex: none;
    padding: 12px 8px;
    border-inline-end: 1px solid var(--ds-border);
    background: var(--ds-panel-bg);
}
.set-nav-h {
    margin: 0;
    padding: 0 10px 8px;
    font-size: 10.5px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.07em;
    color: var(--ds-text-label);
}
.set-nav a {
    display: block;
    padding: 7px 10px;
    border-radius: 6px;
    color: var(--ds-text-secondary);
    text-decoration: none;
}
.set-nav a:hover {
    background: var(--ds-row-hover);
}
.set-nav a.on {
    background: var(--ds-inset-bg);
    color: var(--ds-text-primary);
    font-weight: 600;
}
.set-main {
    flex: 1;
    min-width: 0;
    padding: 18px 24px 64px;
    display: flex;
    flex-direction: column;
    gap: 14px;
    max-width: 980px;
}
.set-main.full {
    max-width: none;
}
.set-ph {
    display: flex;
    gap: 12px;
    align-items: flex-start;
    flex-wrap: wrap;
}
.set-ph > div:first-child {
    flex: 1;
    min-width: 240px;
}
.set h1 {
    margin: 0;
    font-size: 20px;
    font-weight: 600;
    line-height: 1.3;
    letter-spacing: -0.01em;
    overflow-wrap: anywhere;
}
.set h2 {
    margin: 0;
    font-size: 14px;
    font-weight: 600;
}
.set-crumb,
.set-muted {
    margin: 0;
    font-size: 11.5px;
    color: var(--ds-text-muted);
}
.set-sub {
    margin: 4px 0 0;
    max-width: 68ch;
    color: var(--ds-text-secondary);
}
.set-acts {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}
.set-btn {
    min-height: 34px;
    padding: 0 12px;
    border-radius: 8px;
    border: 1px solid var(--ds-border-strong);
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font: inherit;
    font-size: 12.5px;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    cursor: pointer;
    text-decoration: none;
}
.set-btn.p {
    background: var(--ds-accent);
    border-color: var(--ds-accent);
    color: var(--ds-accent-contrast);
}
.set-btn.danger {
    background: var(--ds-danger-text);
    border-color: var(--ds-danger-text);
    color: var(--ds-panel-bg);
}
.set-btn.sm {
    min-height: 28px;
    padding: 0 10px;
    font-size: 11.5px;
}
.set-btn:disabled {
    cursor: default;
    background: var(--ds-inset-bg);
    border-color: var(--ds-border);
    color: var(--ds-text-muted);
}
.set-link {
    background: none;
    border: 0;
    padding: 0;
    font: inherit;
    font-weight: 600;
    color: var(--ds-text-primary);
    text-decoration: underline;
    text-underline-offset: 2px;
    cursor: pointer;
}
.set-chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 1px 8px;
    border-radius: 999px;
    border: 1px solid var(--ds-border-strong);
    background: var(--ds-panel-bg);
    color: var(--ds-text-secondary);
    font-size: 11px;
    font-weight: 600;
    line-height: 1.6;
}
.set-chip.warn {
    background: var(--ds-warn-bg);
    border-color: var(--ds-warn-border);
    color: var(--ds-warn-text);
}
.set-chip.ok {
    background: var(--ds-success-bg);
    border-color: transparent;
    color: var(--ds-success-text);
}
.set-chip.bad {
    background: var(--ds-danger-bg);
    border-color: var(--ds-danger-border);
    color: var(--ds-danger-text);
}
.set-card {
    background: var(--ds-panel-bg);
    border: 1px solid var(--ds-border);
    border-radius: 10px;
}
.set-card.pad {
    padding: 14px 16px;
    margin: 0;
}
.set-card-h {
    display: block;
    padding: 10px 16px;
    font-weight: 600;
    color: var(--ds-text-primary);
    border-block-end: 1px solid var(--ds-border-soft);
}
.set-narrow,
.set-note {
    display: flex;
    gap: 10px;
    margin: 0;
    padding: 12px 14px;
    border-radius: 10px;
    border: 1px solid var(--ds-border);
    background: var(--ds-panel-soft);
}
.set-note.warn {
    background: var(--ds-warn-bg);
    border-color: var(--ds-warn-border);
    color: var(--ds-warn-text);
}
.set-bad {
    margin: 0;
    padding: 10px 14px;
    border-radius: 10px;
    background: var(--ds-danger-bg);
    color: var(--ds-danger-text);
}
.set-good {
    margin: 0;
    padding: 10px 14px;
    border-radius: 10px;
    background: var(--ds-success-bg);
    color: var(--ds-success-text);
}
.set-found {
    display: grid;
    gap: 12px;
}
.set-found-h {
    display: flex;
    gap: 10px;
    align-items: baseline;
    flex-wrap: wrap;
}
.set-found-h .set-btn {
    margin-inline-start: auto;
}
.set-hit {
    display: grid;
    gap: 2px;
    padding: 10px 16px;
    color: inherit;
    text-decoration: none;
    border-block-start: 1px solid var(--ds-border-soft);
}
.set-hit:hover {
    background: var(--ds-row-hover);
}
.set-hit-l {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    align-items: center;
}
.set-hit-v {
    font-weight: 600;
}
.set code {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11.5px;
    color: var(--ds-text-muted);
    overflow-wrap: anywhere;
}
.set-help {
    color: var(--ds-text-secondary);
    max-width: 68ch;
}
.set-in {
    min-height: 36px;
    padding: 0 10px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 8px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font: inherit;
}
textarea.set-in {
    padding: 8px 10px;
}
.set-in[aria-invalid='true'] {
    border-color: var(--ds-danger-text);
}
.tabs {
    display: flex;
    gap: 4px;
    border-block-end: 1px solid var(--ds-border);
}
.tabs a,
.tabs button {
    padding: 8px 12px;
    border: 0;
    border-block-end: 2px solid transparent;
    background: none;
    font: inherit;
    font-weight: 600;
    color: var(--ds-text-muted);
    text-decoration: none;
    cursor: pointer;
}
.tabs .on {
    color: var(--ds-text-primary);
    border-color: var(--ds-accent);
}
@media (max-width: 767px) {
    .set-burger {
        display: block;
    }
    .set-mark {
        display: none;
    }
    .set-back {
        display: none;
    }
    .set-top {
        padding: 0 12px;
        gap: 8px;
    }
    .set-search {
        height: 44px;
    }
    .set-search kbd {
        display: none;
    }
    .set-nav {
        display: none;
        position: fixed;
        inset: 52px 0 0;
        width: auto;
        overflow: auto;
        z-index: 30;
    }
    .set-nav.open {
        display: block;
    }
    .set-nav a {
        min-height: 44px;
        display: flex;
        align-items: center;
        gap: 4px;
    }
    .set-main {
        padding: 14px 14px 48px;
    }
    .set-btn,
    .set-btn.sm {
        min-height: 44px;
    }
}
.sw {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 30px;
    padding: 0;
    border: 0;
    background: none;
    color: inherit;
    font: inherit;
    font-weight: 600;
    cursor: pointer;
}
.sw-k {
    position: relative;
    width: 40px;
    height: 23px;
    border-radius: 999px;
    border: 1px solid var(--ds-text-muted);
    background: var(--ds-inset-bg);
    flex: none;
}
.sw-k::after {
    content: '';
    position: absolute;
    inset-block-start: 2px;
    inset-inline-start: 2px;
    width: 17px;
    height: 17px;
    border-radius: 50%;
    background: var(--ds-text-muted);
}
.sw[aria-checked='true'] .sw-k {
    background: var(--ds-accent);
    border-color: var(--ds-accent);
}
.sw[aria-checked='true'] .sw-k::after {
    inset-inline-start: auto;
    inset-inline-end: 2px;
    background: var(--ds-accent-contrast);
}
.sw:disabled {
    cursor: default;
    color: var(--ds-text-muted);
}
</style>
