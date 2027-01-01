<script setup lang="ts">
// Doc 15 §8 (B5-S04, B5-S05): the frame around every page of the report area — a slim top bar with the way back to the
// inbox, the menu, the page's own head (title, one line under it, its buttons) and the content. Below 1024 px the menu
// is a drawer behind ☰; a report page shows ‹ to the reports home in that place, as drawn. `active` is the key of the
// page in the menu: home · live · dashboards · exports · schedules · a family · dashboard:{id}.
// Slots: sub (the line under the title), actions (buttons at the end of the head), bar (full-width strip under the head,
// the filter bar), default.
import { computed, ref } from 'vue';
import NavGroups from './NavGroups.vue';
import { useDialog } from './useDialog';
import { useReportNav } from './nav';
import { sayer, type Copy } from './words';

const props = defineProps<{ copy: Copy; active: string; title: string }>();

const say = computed(() => sayer(props.copy));
const nav = useReportNav();
const groups = computed(() => nav.value?.groups ?? []);
const onFamily = computed(() =>
    groups.value.some((g) => g.key === 'families' && g.links.some((l) => l.key === props.active)),
);

const menuOpen = ref(false);
const drawer = ref<HTMLElement | null>(null);
useDialog(menuOpen, drawer, () => (menuOpen.value = false));
</script>

<template>
    <div class="rp-shell" data-testid="reports-shell">
        <a href="#rp-content" class="rp-skip">{{ say('shell.skip') }}</a>
        <header class="rp-top">
            <a
                v-if="nav?.back"
                :href="nav.back.href"
                class="rp-back"
                data-testid="reports-back-inbox"
            >
                <span aria-hidden="true">‹</span> {{ nav.back.label }}
            </a>
            <span class="rp-top-name">{{ nav?.entry.label ?? say('nav.entry') }}</span>
        </header>
        <div class="rp-body">
            <nav class="rp-nav" :aria-label="say('shell.menu')" data-testid="reports-nav">
                <NavGroups :groups="groups" :active="active" />
            </nav>
            <main id="rp-content" class="rp-main" tabindex="-1">
                <div class="rp-head">
                    <a
                        v-if="onFamily && nav"
                        :href="nav.entry.href"
                        class="rp-head-btn"
                        :aria-label="say('shell.to_home')"
                        data-testid="reports-to-home"
                        ><span aria-hidden="true">‹</span></a
                    >
                    <button
                        v-else
                        type="button"
                        class="rp-head-btn"
                        :aria-label="say('shell.open_menu')"
                        :aria-expanded="menuOpen"
                        data-testid="reports-menu"
                        @click="menuOpen = true"
                    >
                        <span aria-hidden="true">☰</span>
                    </button>
                    <div class="rp-head-l">
                        <h1 class="rp-h1">{{ title }}</h1>
                        <div v-if="$slots.sub" class="rp-sub"><slot name="sub" /></div>
                    </div>
                    <div v-if="$slots.actions" class="rp-acts"><slot name="actions" /></div>
                </div>
                <slot name="bar" />
                <div class="rp-content"><slot /></div>
            </main>
        </div>
        <Teleport to="body">
            <div
                v-if="menuOpen"
                class="rp-veil"
                data-testid="reports-drawer"
                @click.self="menuOpen = false"
            >
                <div
                    ref="drawer"
                    class="rp-drawer"
                    role="dialog"
                    aria-modal="true"
                    :aria-label="say('shell.menu')"
                    tabindex="-1"
                >
                    <div class="rp-drawer-h">
                        <a v-if="nav?.back" :href="nav.back.href" class="rp-back">
                            <span aria-hidden="true">‹</span> {{ nav.back.label }}
                        </a>
                        <button
                            type="button"
                            class="rp-x"
                            :aria-label="say('shell.close')"
                            @click="menuOpen = false"
                        >
                            <span aria-hidden="true">✕</span>
                        </button>
                    </div>
                    <NavGroups :groups="groups" :active="active" />
                </div>
            </div>
        </Teleport>
    </div>
</template>

<style>
/* The sheet of the report area (B5-S04 … S06 on the B1-DS tokens). Not scoped: the pages of the area share it. */
.rp-shell {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    background: var(--ds-page-bg);
    color: var(--ds-text-primary);
    font-size: 12.5px;
    line-height: 1.45;
}
.rp-skip {
    position: absolute;
    inset-inline-start: 8px;
    top: -60px;
    z-index: 70;
    padding: 10px 14px;
    border-radius: 8px;
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
    font-weight: 600;
}
.rp-skip:focus {
    top: 6px;
}
.rp-top {
    height: 52px;
    flex: none;
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 0 16px;
    background: var(--ds-panel-bg);
    border-block-end: 1px solid var(--ds-border);
}
.rp-back {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-height: 36px;
    padding: 0 12px;
    border: 1px solid var(--ds-border);
    border-radius: 8px;
    color: var(--ds-text-primary);
    font-size: 12px;
    font-weight: 600;
    text-decoration: none;
}
.rp-top-name {
    font-size: 13px;
    font-weight: 600;
}
.rp-body {
    display: flex;
    flex: 1;
    min-height: 0;
}
.rp-nav {
    width: 210px;
    flex: none;
    padding: 12px 8px;
    border-inline-end: 1px solid var(--ds-border);
}
.rp-nav-group + .rp-nav-group {
    margin-top: 18px;
}
.rp-nav-group ul {
    list-style: none;
    margin: 0;
    padding: 0;
}
.rp-nav-h {
    margin: 0;
    padding: 0 8px 8px;
    font-size: 10.5px;
    font-weight: 600;
    letter-spacing: 0.07em;
    text-transform: uppercase;
    color: var(--ds-text-label);
}
.rp-nav-a {
    display: flex;
    align-items: center;
    gap: 9px;
    min-height: 30px;
    padding: 5px 9px;
    border-radius: 6px;
    color: var(--ds-text-primary);
    text-decoration: none;
}
.rp-nav-a:hover {
    background: var(--ds-row-hover);
}
.rp-nav-a.on {
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
    font-weight: 600;
}
.rp-nav-g {
    width: 14px;
    flex: none;
    text-align: center;
}
.rp-nav-t {
    min-width: 0;
    overflow-wrap: anywhere;
}
.rp-main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    outline: none;
}
.rp-head {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    flex-wrap: wrap;
    padding: 14px 18px 12px;
}
.rp-head-btn {
    display: none;
    width: 44px;
    height: 44px;
    flex: none;
    place-items: center;
    border: 0;
    border-radius: 8px;
    background: transparent;
    color: var(--ds-text-primary);
    font-size: 18px;
    text-decoration: none;
    cursor: pointer;
}
.rp-head-l {
    flex: 1 1 260px;
    min-width: 0;
}
.rp-h1 {
    margin: 0;
    font-size: 20px;
    font-weight: 600;
    line-height: 1.3;
    letter-spacing: -0.01em;
    overflow-wrap: anywhere;
}
.rp-sub {
    margin-top: 2px;
    color: var(--ds-text-muted);
    font-size: 12px;
}
.rp-acts {
    margin-inline-start: auto;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
}
.rp-content {
    display: flex;
    flex-direction: column;
    gap: 14px;
    padding: 2px 18px 28px;
    min-width: 0;
}
.rp-card {
    background: var(--ds-panel-bg);
    border: 1px solid var(--ds-border);
    border-radius: 10px;
    min-width: 0;
}
.rp-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    min-height: 32px;
    padding: 0 12px;
    border: 1px solid var(--ds-border);
    border-radius: 8px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font: inherit;
    font-size: 12px;
    font-weight: 600;
    text-decoration: none;
    white-space: nowrap;
    cursor: pointer;
}
.rp-btn:hover {
    background: var(--ds-row-hover);
}
.rp-btn.p {
    border-color: var(--ds-accent);
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
}
.rp-btn:disabled {
    background: var(--ds-inset-bg);
    color: var(--ds-text-muted);
    cursor: default;
}
.rp-link {
    border: 0;
    padding: 0;
    background: none;
    color: var(--ds-text-primary);
    font: inherit;
    font-weight: 600;
    text-decoration: underline;
    text-underline-offset: 2px;
    cursor: pointer;
}
.rp-x {
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    flex: none;
    border: 0;
    border-radius: 8px;
    background: none;
    color: var(--ds-text-secondary);
    font-size: 14px;
    cursor: pointer;
}
.rp-x:hover {
    background: var(--ds-row-hover);
}
.rp-shell :focus-visible,
.rp-veil :focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 2px;
}
.rp-veil {
    position: fixed;
    inset: 0;
    z-index: 60;
    background: color-mix(in srgb, var(--ds-text-ink) 40%, transparent);
    color: var(--ds-text-primary);
    font-size: 12.5px;
    line-height: 1.45;
}
[data-theme='dark'] .rp-veil {
    background: color-mix(in srgb, var(--ds-page-bg) 75%, transparent);
}
.rp-drawer {
    width: min(300px, 86vw);
    height: 100%;
    padding: 8px 8px 24px;
    overflow-y: auto;
    background: var(--ds-page-bg);
    border-inline-end: 1px solid var(--ds-border);
    outline: none;
}
.rp-drawer-h {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding-block-end: 10px;
}
.rp-drawer .rp-nav-a,
.rp-drawer .rp-back {
    min-height: 44px;
}
.rp-drawer .rp-x {
    margin-inline-start: auto;
}
.rp-in {
    width: 100%;
    min-height: 34px;
    padding: 5px 9px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 7px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font: inherit;
    font-size: 12.5px;
    font-weight: 400;
}
[data-theme='dark'] .rp-in {
    color-scheme: dark;
}
.rp-wrong {
    flex-basis: 100%;
    margin: 0;
    color: var(--ds-danger-text);
    font-size: 12px;
}
.rp-hint {
    margin: 10px 0 0;
    color: var(--ds-text-muted);
    font-size: 11.5px;
}
.rp-bone {
    display: block;
    height: 12px;
    border-radius: 4px;
    background: var(--ds-inset-bg);
    animation: rp-bone 1.4s ease-in-out infinite alternate; /* stilled for everybody who asks for less motion, app.css */
}
@keyframes rp-bone {
    to {
        opacity: 0.45;
    }
}
.rp-narrow-only,
.rp-act-g {
    display: none;
}
.rp-act-t {
    display: contents;
}
@media (max-width: 1023px) {
    .rp-top,
    .rp-nav {
        display: none;
    }
    .rp-head {
        align-items: center;
        gap: 6px;
        padding: 8px;
        background: var(--ds-panel-bg);
        border-block-end: 1px solid var(--ds-border);
    }
    .rp-head-btn {
        display: grid;
    }
    .rp-head-l {
        flex-basis: 130px;
    }
    .rp-h1 {
        font-size: 15px;
    }
    .rp-sub {
        min-height: 2lh; /* the compared days come with the numbers */
        margin: 0;
        font-size: 11.5px;
    }
    .rp-content {
        padding: 12px 12px 28px;
        gap: 12px;
    }
}
@media (max-width: 639px) {
    .rp-btn {
        flex: none;
        min-width: 44px;
        min-height: 44px;
    }
    .rp-wide-only {
        display: none;
    }
    /* the head of a phone has room for the signs only; the words stay for a screen reader */
    .rp-act-g {
        display: inline;
    }
    .rp-act-t {
        position: absolute;
        width: 1px;
        height: 1px;
        overflow: hidden;
        display: block;
        clip-path: inset(50%);
    }
    .rp-narrow-only {
        display: inline;
    }
}
/* boxes and date fields that the browser draws follow the theme too */
[data-theme='dark'] [class^='rp-'] input {
    color-scheme: dark;
}
</style>
