<script setup lang="ts">
// B6-S11: the chrome of every settings page. Top bar with the search over all keys (⌘K) and the
// stop button, the groups on the left, the page in the middle. The menu comes from the server
// with the rows this person may open. Under 768 px the page reads and does not edit (Doc 16 §9),
// unless the page says it is one that works on a phone.
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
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
// B6-J, K, L: another page is on its way. What takes a blink shows nothing at all, and a page that only
// looks again or filters its own list keeps standing: somebody may be writing in it.
const loading = ref(false);
let soon: ReturnType<typeof setTimeout> | undefined;
function coming(): void {
    clearTimeout(soon);
    soon = setTimeout(() => (loading.value = true), 250);
}
function here(): void {
    clearTimeout(soon);
    loading.value = false;
}
function leave(e: MouseEvent): void {
    if (e.button === 0 && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey) coming();
}
const stopListening = [
    router.on('start', (e) => {
        if (e.detail.visit.url.pathname !== window.location.pathname) coming();
    }),
    router.on('finish', here),
];
onMounted(() => window.addEventListener('pageshow', here)); // back from another page: as it was left
onMounted(() => window.addEventListener('keydown', key));
onBeforeUnmount(() => {
    stopListening.forEach((stop) => stop());
    window.removeEventListener('pageshow', here);
    window.removeEventListener('keydown', key);
    clearTimeout(timer);
    clearTimeout(soon);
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
                    @click="leave"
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
                    <div
                        v-if="loading"
                        role="status"
                        :aria-label="s('loading')"
                        data-testid="loading"
                    >
                        <div v-for="n in 5" :key="n" class="set-skel" />
                    </div>
                    <div v-show="!loading" class="set-stack"><slot /></div>
                </template>
            </main>
        </div>
    </div>
</template>

<style src="../../../css/settings.css"></style>
