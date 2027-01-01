<script setup lang="ts">
// B6-S04 — Menu designer (FR-27; rows E01–E06, E12, E13, §K). One layout with a label for each
// language; the draft is saved on the server and reaches nobody until Publish; every version can
// be made live again. Dragging is never the only way: rows and buttons have arrow buttons, and §K's
// keys work on every button (Space picks up, arrows move, Esc puts back, a live region announces).
// Under 1024 px the page is read-only (E13).
import { computed, nextTick, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import BotPicker from '../../../Components/Telegram/BotPicker.vue';
import MenuButtonPanel from '../../../Components/Telegram/MenuButtonPanel.vue';
import MenuPreviews from '../../../Components/Telegram/MenuPreviews.vue';
import TelegramDialog from '../../../Components/Telegram/TelegramDialog.vue';
import TelegramScreen from '../../../Components/Telegram/TelegramScreen.vue';
import {
    isTranslated,
    kindOf,
    optionOf,
    shown,
    toPage,
    toSend,
    uid,
    type BotLines,
    type Language,
    type MenuButton,
    type MenuRow,
    type Options,
    type SentRow,
    type Version,
} from '../../../Components/Telegram/menu';
import {
    fill,
    useLeaveGuard,
    useWide,
    when,
    type BotChoice,
} from '../../../Components/Telegram/designer';
import { useTelegramAdmin } from '../../../Components/Telegram/telegramAdmin';

const props = defineProps<{
    bot: BotChoice | null;
    bots: BotChoice[];
    menu: {
        rows: SentRow[];
        live: SentRow[];
        has_draft: boolean;
        seen: string;
        versions: Version[];
    } | null;
    options: Options;
    suggestions: SentRow[];
    botLines: BotLines;
    limits: { buttons: number; row: number; label: number; note: number };
    t: Record<string, string>;
    nav: Record<string, string>;
    shared: Record<string, string>;
    tabs: { key: string; href: string; label: string; active: boolean }[];
}>();

type Place = { row: number; idx: number };

const wide = useWide();
const readonly = computed(() => !wide.value);
const lang = ref<Language>('en');
const rows = ref<MenuRow[]>(toPage(props.menu?.rows ?? []));
const selected = ref<Place | null>(rows.value[0]?.buttons.length ? { row: 0, idx: 0 } : null);
const historyOpen = ref(false);
const publishing = ref(false);
const restoring = ref<Version | null>(null);
const note = ref('');
const announcement = ref('');
const { busy, notice, problem, send } = useTelegramAdmin(() => props.shared.failed ?? '');

const saved = computed(() => JSON.stringify(toSend(toPage(props.menu?.rows ?? []))));
const unsaved = computed(() => JSON.stringify(toSend(rows.value)) !== saved.value);
useLeaveGuard(unsaved);
// The server's answer is the new truth of this page, but a restore changes only what is live: work that
// was not saved yet stays on the screen.
let keepRows = false;
watch(
    () => props.menu?.seen,
    () => {
        if (keepRows) {
            keepRows = false;
            return;
        }
        rows.value = toPage(props.menu?.rows ?? []);
        if (!at(selected.value)) selected.value = null;
    },
);

const live = computed(() => props.menu?.versions.find((v) => v.live) ?? null);
const state = computed(() => {
    if (unsaved.value) return props.t.draft_unsaved;
    if (props.menu?.has_draft) return props.t.draft_saved;
    return live.value
        ? fill(props.t.state_live, { version: live.value.version })
        : props.t.state_none;
});
const all = computed(() => rows.value.flatMap((r) => r.buttons));
const done = computed<Record<Language, number>>(() => ({
    en: all.value.filter((b) => b.label.trim() !== '').length,
    am: all.value.filter(isTranslated).length,
}));
const missingAm = computed(() => all.value.length - done.value.am);
const full = computed(() => all.value.length >= props.limits.buttons);

const at = (place: Place | null): MenuButton | null =>
    place ? (rows.value[place.row]?.buttons[place.idx] ?? null) : null;
const chosen = computed(() => at(selected.value));
const untranslated = (b: MenuButton): boolean => lang.value === 'am' && !isTranslated(b);
const labelOf = (b: MenuButton): string => shown(b, lang.value) || (props.t.new_button ?? '');

/** "Form · Withdrawal check", or what is still open about this button. */
function opens(b: MenuButton): string {
    const kind = kindOf(b.target);
    if (!kind) return props.t.no_target ?? '';
    const word = props.t[`target_${kind}`] ?? '';
    if (kind === 'ai_chat' || kind === 'human_handoff') return word;
    if (!b.target?.ref) return props.t.no_target ?? '';
    const detail =
        kind === 'url'
            ? b.target.ref.replace(/^https:\/\//, '')
            : (optionOf(b.target, props.options)?.name ?? props.t.gone ?? '');
    return `${word} · ${detail}`;
}

// ── building ───────────────────────────────────────────────────────────────
function addRow(): void {
    if (full.value) return;
    rows.value.push({ uid: uid(), buttons: [] });
    addButton(rows.value.length - 1);
}
function addButton(row: number): void {
    const target = rows.value[row];
    if (!target || full.value || target.buttons.length >= props.limits.row) return;
    target.buttons.push({ uid: uid(), label: '', label_am: null, target: null });
    selected.value = { row, idx: target.buttons.length - 1 };
    void nextTick(() => document.querySelector<HTMLElement>('[data-testid="label-en"]')?.focus());
}
function removeButton(): void {
    if (!selected.value) return;
    const { row, idx } = selected.value;
    rows.value[row]?.buttons.splice(idx, 1);
    if (!rows.value[row]?.buttons.length) rows.value.splice(row, 1);
    selected.value = null;
}
function suggest(): void {
    rows.value = toPage(props.suggestions);
    selected.value = { row: 0, idx: 0 };
}

// ── moving: arrow buttons, §K keys and the pointer all end here ───────────────
function moveButton(from: Place, to: Place): Place | null {
    const source = rows.value[from.row];
    const target = rows.value[to.row];
    if (!source || !target) return null;
    if (from.row !== to.row && target.buttons.length >= props.limits.row) return null;
    const [button] = source.buttons.splice(from.idx, 1);
    if (!button) return null;
    const idx = Math.max(0, Math.min(to.idx, target.buttons.length));
    target.buttons.splice(idx, 0, button);
    selected.value = { row: to.row, idx };
    return selected.value;
}
function moveRow(from: number, to: number): void {
    if (readonly.value || to < 0 || to >= rows.value.length || from === to) return;
    const [row] = rows.value.splice(from, 1);
    if (!row) return;
    rows.value.splice(to, 0, row);
    selected.value = null;
    announcement.value = fill(props.t.sr_row_moved, {
        from: from + 1,
        to: to + 1,
        count: rows.value.length,
    });
}

const grabbed = ref<Place | null>(null);
let before: MenuRow[] | null = null;

function announce(key: string, place: Place): void {
    const button = at(place);
    if (!button) return;
    announcement.value = fill(props.t[key], {
        label: labelOf(button),
        row: place.row + 1,
        position: place.idx + 1,
        count: rows.value[place.row]?.buttons.length ?? 0,
    });
}
function step(from: Place, dRow: number, dIdx: number): Place | null {
    const to = { row: from.row + dRow, idx: from.idx + dIdx };
    const inRow = rows.value[from.row]?.buttons.length ?? 0;
    if (dIdx !== 0 && (to.idx < 0 || to.idx >= inRow)) return null;
    const moved = moveButton(from, to);
    if (moved) announce('sr_moved', moved);
    return moved;
}
const focusGrip = (place: Place): void =>
    void nextTick(() =>
        document.querySelector<HTMLElement>(`[data-grip="${place.row}-${place.idx}"]`)?.focus(),
    );

function onGripKey(e: KeyboardEvent, row: number, idx: number): void {
    if (readonly.value) return;
    if (e.key === ' ') {
        e.preventDefault();
        if (grabbed.value) {
            announce('sr_dropped', grabbed.value);
            grabbed.value = null;
            before = null;
        } else {
            before = copyOfRows();
            grabbed.value = { row, idx };
            selected.value = { row, idx };
            announce('sr_grabbed', { row, idx });
        }
        return;
    }
    if (!grabbed.value) return;
    if (e.key === 'Escape') {
        e.preventDefault();
        letGo();
        return;
    }
    const steps: Record<string, [number, number]> = {
        ArrowUp: [-1, 0],
        ArrowDown: [1, 0],
        ArrowLeft: [0, -1],
        ArrowRight: [0, 1],
    };
    const delta = steps[e.key];
    if (!delta) return;
    e.preventDefault();
    const moved = step(grabbed.value, delta[0], delta[1]);
    if (moved) {
        grabbed.value = moved;
        focusGrip(moved);
    }
}
const copyOfRows = (): MenuRow[] => JSON.parse(JSON.stringify(rows.value)) as MenuRow[];
function letGo(): void {
    const button = at(grabbed.value);
    if (!button || !before) return;
    rows.value = before;
    before = null;
    grabbed.value = null;
    const row = rows.value.findIndex((r) => r.buttons.some((b) => b.uid === button.uid));
    const idx = rows.value[row]?.buttons.findIndex((b) => b.uid === button.uid) ?? 0;
    selected.value = { row, idx };
    announcement.value = fill(props.t.sr_cancelled, { label: labelOf(button) });
    focusGrip({ row, idx });
}

// The pointer: a button is dropped on a row or on another button, a row on another row.
const dragged = ref<{ kind: 'row' | 'button'; row: number; idx: number } | null>(null);
function drag(e: DragEvent, kind: 'row' | 'button', row: number, idx = 0): void {
    if (readonly.value) return e.preventDefault();
    e.stopPropagation();
    e.dataTransfer?.setData('text/plain', '');
    dragged.value = { kind, row, idx };
}
function mayDrop(row: number): boolean {
    const d = dragged.value;
    return (
        !!d &&
        (d.kind === 'row' ||
            d.row === row ||
            (rows.value[row]?.buttons.length ?? 0) < props.limits.row)
    );
}
function drop(row: number, idx: number): void {
    const d = dragged.value;
    dragged.value = null;
    if (!d) return;
    if (d.kind === 'row') moveRow(d.row, row);
    else {
        const moved = moveButton({ row: d.row, idx: d.idx }, { row, idx });
        if (moved) announce('sr_dropped', moved);
    }
}

// ── the server ─────────────────────────────────────────────────────────────
async function act(
    what: string,
    method: 'PUT' | 'POST',
    body: Record<string, unknown>,
): Promise<number | null> {
    const answer = await send(what, method, `bots/${props.bot?.id}/menu/${what}`, {
        ...body,
        seen: props.menu?.seen,
    });
    if (!answer) return null;
    router.reload({ only: ['menu'] });
    return answer.version ?? 0;
}
async function saveDraft(): Promise<void> {
    if ((await act('draft', 'PUT', { rows: toSend(rows.value) })) !== null)
        notice.value = props.t.saved_notice ?? '';
}
async function publish(): Promise<void> {
    const version = await act('publish', 'POST', { rows: toSend(rows.value), note: note.value });
    if (version === null) return;
    publishing.value = false;
    note.value = '';
    notice.value = fill(props.t.published_notice, { version, bot: props.bot?.username ?? '' });
}
async function restore(): Promise<void> {
    keepRows = unsaved.value;
    const version = await act('restore', 'POST', { version: restoring.value?.version });
    if (version === null) {
        keepRows = false;
        return;
    }
    restoring.value = null;
    notice.value = fill(props.t.restored_notice, { version });
}
function open(dialog: Version | 'publish'): void {
    problem.value = '';
    if (dialog === 'publish') publishing.value = true;
    else restoring.value = dialog;
}

const quiet = { borderColor: 'var(--ds-border-strong)', color: 'var(--ds-text-secondary)' };
const strong = { background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' };
const pane = { borderColor: 'var(--ds-border)', background: 'var(--ds-panel-bg)' };
const warn = {
    borderColor: 'var(--ds-warn-text)',
    background: 'var(--ds-warn-bg)',
    color: 'var(--ds-warn-text)',
};
</script>

<template>
    <TelegramScreen
        :nav="nav"
        :title="t.title ?? ''"
        :subtitle="bot ? `@${bot.username} · ${t[`mode_${bot.mode}`] ?? ''}` : ''"
        :tabs="tabs"
        :notice="notice"
        :problem="publishing || restoring ? '' : problem"
    >
        <template v-if="bot && menu && !readonly" #actions>
            <span
                data-testid="menu-state"
                class="rounded-full border px-3 py-1 text-xs"
                :style="{
                    borderColor: 'var(--ds-border)',
                    background: 'var(--ds-inset-bg)',
                    color: 'var(--ds-text-secondary)',
                }"
                >{{ state }}</span
            >
            <button
                type="button"
                data-action="history"
                :aria-expanded="historyOpen"
                class="min-h-[44px] rounded-lg border px-4 text-sm font-medium"
                :style="quiet"
                @click="historyOpen = !historyOpen"
            >
                {{ t.version_history }}
            </button>
            <button
                type="button"
                data-action="save-draft"
                :disabled="!unsaved || busy !== ''"
                class="min-h-[44px] rounded-lg border px-4 text-sm font-medium"
                :style="
                    unsaved && !busy
                        ? quiet
                        : {
                              borderColor: 'var(--ds-border)',
                              color: 'var(--ds-text-muted)',
                              background: 'var(--ds-inset-bg)',
                          }
                "
                @click="saveDraft"
            >
                {{ busy === 'draft' ? t.working : t.save_draft }}
            </button>
            <button
                type="button"
                data-action="publish"
                class="min-h-[44px] rounded-lg px-4 text-sm font-semibold"
                :style="strong"
                @click="open('publish')"
            >
                {{ t.publish }}
            </button>
        </template>

        <!-- §13: every move is said in words -->
        <div aria-live="polite" class="sr-only" data-testid="reorder-live">{{ announcement }}</div>

        <BotPicker page="menu" :bots="bots" :current="bot?.id ?? null" :words="shared" />

        <template v-if="bot && menu">
            <!-- E13 -->
            <p
                v-if="readonly"
                data-frame="E13"
                class="mt-3 rounded-lg border px-3 py-2 text-xs"
                :style="{
                    borderColor: 'var(--ds-border-strong)',
                    background: 'var(--ds-inset-bg)',
                    color: 'var(--ds-text-secondary)',
                }"
            >
                <span class="font-medium" :style="{ color: 'var(--ds-text-primary)' }">{{
                    t.readonly_notice
                }}</span>
                {{ t.readonly_body }}
            </p>

            <!-- E04 — language tabs with completeness -->
            <div
                data-frame="E04"
                class="mt-4 flex flex-wrap items-center gap-2"
                role="group"
                :aria-label="t.title"
            >
                <button
                    v-for="l in ['en', 'am'] as const"
                    :key="l"
                    type="button"
                    :aria-pressed="lang === l"
                    :data-language="l"
                    class="min-h-[44px] rounded-lg border px-4 text-sm font-medium"
                    :style="lang === l ? { ...strong, borderColor: 'var(--ds-accent)' } : quiet"
                    @click="lang = l"
                >
                    {{ l === 'en' ? 'English' : 'አማርኛ' }}
                    <span
                        class="ms-1 rounded-full px-2 py-0.5 text-[10px] font-semibold"
                        :style="
                            done[l] < all.length
                                ? { background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }
                                : {
                                      background: 'var(--ds-inset-bg)',
                                      color: 'var(--ds-text-secondary)',
                                  }
                        "
                        >{{ done[l] }}/{{ all.length }}</span
                    >
                </button>
                <span class="ms-auto text-xs" :style="{ color: 'var(--ds-text-secondary)' }">{{
                    fill(t.buttons_used, { used: all.length })
                }}</span>
            </div>
            <p
                v-if="lang === 'am' && missingAm > 0"
                class="mt-2 text-xs"
                :style="{ color: 'var(--ds-warn-text)' }"
            >
                {{ fill(t.am_fallback_note, { count: missingAm }) }}
            </p>
            <div
                v-if="full && !readonly"
                role="status"
                data-frame="E01-full"
                class="mt-3 rounded-lg border px-3 py-2 text-xs"
                :style="warn"
            >
                <strong>{{ t.limit_buttons_title }}</strong> {{ t.limit_buttons_body }}
            </div>

            <div class="mt-4 grid gap-5" :class="wide ? 'grid-cols-[1.25fr_1fr]' : 'grid-cols-1'">
                <!-- E01 — the builder -->
                <section
                    v-if="rows.length"
                    data-frame="E01"
                    class="min-w-0 rounded-xl border p-4"
                    :style="pane"
                >
                    <div class="flex items-center justify-between">
                        <div>
                            <h2 class="text-sm font-semibold">{{ t.buttons_title }}</h2>
                            <p class="text-[11px]" :style="{ color: 'var(--ds-text-secondary)' }">
                                {{ t.rows_hint }}
                            </p>
                        </div>
                        <button
                            v-if="!readonly"
                            type="button"
                            data-action="add-row"
                            :disabled="full"
                            class="min-h-[44px] rounded-lg border px-3 text-xs font-medium disabled:opacity-50"
                            :style="quiet"
                            @click="addRow"
                        >
                            {{ t.add_row }}
                        </button>
                    </div>

                    <div
                        v-for="(row, ri) in rows"
                        :key="row.uid"
                        :data-row="ri"
                        class="mt-3 rounded-lg border p-3"
                        :style="{
                            borderColor: 'var(--ds-border)',
                            background: 'var(--ds-panel-soft)',
                        }"
                        @dragover="mayDrop(ri) && $event.preventDefault()"
                        @drop.prevent="drop(ri, row.buttons.length)"
                    >
                        <div class="flex items-center justify-between">
                            <span
                                class="text-[10px] font-semibold uppercase tracking-wide"
                                :class="{ 'cursor-grab': !readonly }"
                                :draggable="!readonly"
                                :style="{ color: 'var(--ds-text-secondary)' }"
                                @dragstart="drag($event, 'row', ri)"
                                @dragend="dragged = null"
                            >
                                <span v-if="!readonly" aria-hidden="true">⠿ </span
                                >{{ fill(t.row_label, { row: ri + 1 }) }}</span
                            >
                            <!-- E12 — a button for every move of a row -->
                            <span v-if="!readonly" class="flex gap-1">
                                <button
                                    type="button"
                                    data-action="row-up"
                                    :aria-label="fill(t.move_row_up, { row: ri + 1 })"
                                    :disabled="ri === 0"
                                    class="min-h-[44px] min-w-[44px] rounded-lg border text-sm disabled:opacity-40"
                                    :style="quiet"
                                    @click="moveRow(ri, ri - 1)"
                                >
                                    ↑
                                </button>
                                <button
                                    type="button"
                                    data-action="row-down"
                                    :aria-label="fill(t.move_row_down, { row: ri + 1 })"
                                    :disabled="ri === rows.length - 1"
                                    class="min-h-[44px] min-w-[44px] rounded-lg border text-sm disabled:opacity-40"
                                    :style="quiet"
                                    @click="moveRow(ri, ri + 1)"
                                >
                                    ↓
                                </button>
                                <button
                                    v-if="!row.buttons.length"
                                    type="button"
                                    data-action="remove-row"
                                    :aria-label="fill(t.remove_row, { row: ri + 1 })"
                                    class="min-h-[44px] min-w-[44px] rounded-lg border text-sm"
                                    :style="quiet"
                                    @click="rows.splice(ri, 1)"
                                >
                                    ✕
                                </button>
                            </span>
                        </div>

                        <p
                            v-if="!row.buttons.length"
                            class="mt-2 text-xs"
                            :style="{ color: 'var(--ds-text-secondary)' }"
                        >
                            {{ t.row_empty }}
                        </p>
                        <div
                            v-else
                            class="mt-2 grid gap-2"
                            :style="{
                                gridTemplateColumns: `repeat(${row.buttons.length}, minmax(0, 1fr))`,
                            }"
                        >
                            <!-- E02 what it opens; E04 untranslated treatment; §K grip -->
                            <button
                                v-for="(b, bi) in row.buttons"
                                :key="b.uid"
                                type="button"
                                :data-grip="`${ri}-${bi}`"
                                :draggable="!readonly"
                                :aria-pressed="chosen === b"
                                class="min-w-0 rounded-lg border p-2 text-start"
                                :style="{
                                    borderColor:
                                        chosen === b
                                            ? 'var(--ds-accent)'
                                            : untranslated(b)
                                              ? 'var(--ds-warn-text)'
                                              : 'var(--ds-border-strong)',
                                    borderWidth: chosen === b ? '2px' : '1px',
                                    borderStyle: untranslated(b) ? 'dashed' : 'solid',
                                    background: untranslated(b)
                                        ? 'var(--ds-warn-bg)'
                                        : 'var(--ds-panel-bg)',
                                    outline:
                                        grabbed && at(grabbed) === b
                                            ? '2px solid var(--ds-focus-ring)'
                                            : undefined,
                                    outlineOffset: '3px',
                                }"
                                @click="selected = { row: ri, idx: bi }"
                                @keydown="onGripKey($event, ri, bi)"
                                @dragstart="drag($event, 'button', ri, bi)"
                                @dragend="dragged = null"
                                @drop.prevent.stop="drop(ri, bi)"
                            >
                                <span class="flex items-center gap-1.5 text-sm font-medium">
                                    <span
                                        v-if="!readonly"
                                        aria-hidden="true"
                                        class="cursor-grab select-none"
                                        >⠿</span
                                    >
                                    <span class="min-w-0 break-words">{{ labelOf(b) }}</span>
                                    <span
                                        v-if="grabbed && at(grabbed) === b"
                                        class="rounded-full px-1.5 text-[10px] font-semibold"
                                        :style="strong"
                                        >{{ t.moving_badge }}</span
                                    >
                                </span>
                                <span
                                    class="mt-0.5 block truncate text-[11px]"
                                    :style="{
                                        color: untranslated(b)
                                            ? 'var(--ds-warn-text)'
                                            : 'var(--ds-text-secondary)',
                                    }"
                                    >{{ untranslated(b) ? t.untranslated_badge : opens(b) }}</span
                                >
                            </button>
                        </div>

                        <div v-if="!readonly" class="mt-2 flex flex-wrap items-center gap-2">
                            <button
                                v-if="row.buttons.length < limits.row"
                                type="button"
                                data-action="add-button"
                                :disabled="full"
                                class="min-h-[44px] rounded-lg border border-dashed px-3 text-xs font-medium disabled:opacity-50"
                                :style="quiet"
                                @click="addButton(ri)"
                            >
                                {{ t.add_button }}
                            </button>
                            <span
                                v-else
                                data-frame="E01-row-full"
                                class="text-[11px]"
                                :style="{ color: 'var(--ds-text-secondary)' }"
                                ><strong>{{ fill(t.limit_row_title, { row: ri + 1 }) }}</strong>
                                {{ fill(t.limit_row_body, { row: ri + 1, next: ri + 2 }) }}</span
                            >
                            <template v-if="selected?.row === ri && row.buttons.length > 1">
                                <button
                                    type="button"
                                    data-action="button-back"
                                    :aria-label="t.button_earlier"
                                    :disabled="selected.idx === 0"
                                    class="ms-auto min-h-[44px] min-w-[44px] rounded-lg border text-sm disabled:opacity-40"
                                    :style="quiet"
                                    @click="step(selected, 0, -1)"
                                >
                                    ←
                                </button>
                                <button
                                    type="button"
                                    data-action="button-on"
                                    :aria-label="t.button_later"
                                    :disabled="selected.idx === row.buttons.length - 1"
                                    class="min-h-[44px] min-w-[44px] rounded-lg border text-sm disabled:opacity-40"
                                    :style="quiet"
                                    @click="step(selected, 0, 1)"
                                >
                                    →
                                </button>
                            </template>
                        </div>
                    </div>

                    <MenuButtonPanel
                        v-if="chosen && !readonly"
                        :key="chosen.uid"
                        :button="chosen"
                        :options="options"
                        :max-label="limits.label"
                        :language="lang"
                        :t="t"
                        @change="Object.assign(chosen, $event)"
                        @remove="removeButton"
                    />

                    <!-- §K key map (drawn) -->
                    <template v-if="!readonly">
                        <dl
                            class="mt-3 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-[11px]"
                            :style="{ color: 'var(--ds-text-secondary)' }"
                        >
                            <dt class="font-mono">Space</dt>
                            <dd>{{ t.key_pickup }}</dd>
                            <dt class="font-mono">← → ↑ ↓</dt>
                            <dd>{{ t.key_move }}</dd>
                            <dt class="font-mono">Esc</dt>
                            <dd>{{ t.key_cancel }}</dd>
                        </dl>
                        <p class="mt-1 text-[11px]" :style="{ color: 'var(--ds-text-secondary)' }">
                            {{ t.drag_note }}
                        </p>
                    </template>
                </section>

                <!-- E06 — empty menu -->
                <section
                    v-else
                    data-frame="E06"
                    class="rounded-xl border p-6 text-center"
                    :style="pane"
                >
                    <h2 class="text-sm font-semibold">{{ t.empty_title }}</h2>
                    <p class="mt-1 text-xs" :style="{ color: 'var(--ds-text-secondary)' }">
                        {{ t.empty_body }}
                    </p>
                    <div v-if="!readonly" class="mt-3 flex flex-wrap justify-center gap-2">
                        <button
                            type="button"
                            data-action="empty-add"
                            class="min-h-[44px] rounded-lg px-4 text-sm font-semibold"
                            :style="strong"
                            @click="addRow"
                        >
                            {{ t.empty_add }}
                        </button>
                        <button
                            type="button"
                            data-action="empty-suggestions"
                            class="min-h-[44px] rounded-lg border px-4 text-sm font-medium"
                            :style="quiet"
                            @click="suggest"
                        >
                            {{ t.empty_suggestions }}
                        </button>
                    </div>
                </section>

                <div class="min-w-0 space-y-4">
                    <!-- E05 — version history -->
                    <section
                        v-if="historyOpen || readonly"
                        data-frame="E05-history"
                        class="rounded-xl border p-4"
                        :style="pane"
                    >
                        <h2 class="text-sm font-semibold">{{ t.version_history }}</h2>
                        <p
                            v-if="!menu.versions.length"
                            class="mt-2 text-xs"
                            :style="{ color: 'var(--ds-text-secondary)' }"
                        >
                            {{ t.history_empty }}
                        </p>
                        <ul class="mt-2 divide-y" :style="{ borderColor: 'var(--ds-border)' }">
                            <li
                                v-for="v in menu.versions"
                                :key="v.version"
                                :data-version="v.version"
                                class="flex items-center justify-between gap-3 py-2 text-xs"
                            >
                                <span class="min-w-0">
                                    <span class="block break-words font-medium"
                                        >v{{ v.version }}{{ v.live ? ` · ${t.live_now}` : ''
                                        }}{{ v.note ? ` · ${v.note}` : '' }}</span
                                    >
                                    <span :style="{ color: 'var(--ds-text-secondary)' }"
                                        >{{ v.by ? `${v.by} · ` : '' }}{{ when(v.at) }} ·
                                        {{ fill(t.button_count, { count: v.buttons }) }}</span
                                    >
                                </span>
                                <span
                                    v-if="v.live"
                                    class="flex-none rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                    :style="{
                                        background: 'var(--ds-success-bg)',
                                        color: 'var(--ds-success-text)',
                                    }"
                                    >● {{ t.published_pill }}</span
                                >
                                <button
                                    v-else-if="!readonly"
                                    type="button"
                                    data-action="restore"
                                    class="min-h-[44px] flex-none rounded-lg border px-3 text-xs font-medium"
                                    :style="quiet"
                                    @click="open(v)"
                                >
                                    {{ t.restore }}
                                </button>
                            </li>
                        </ul>
                        <p
                            v-if="readonly && menu.versions.length > 1"
                            class="mt-2 text-[11px]"
                            :style="{ color: 'var(--ds-text-secondary)' }"
                        >
                            {{ t.readonly_versions_note }}
                        </p>
                    </section>

                    <MenuPreviews :rows="rows" :language="lang" :lines="botLines" :t="t" />
                </div>
            </div>

            <!-- E05 — the confirmation names the bot it changes; a rollback is a publish too -->
            <TelegramDialog
                v-if="publishing || restoring"
                :data-frame="publishing ? 'E05-publish' : 'E05-restore'"
                :title="
                    publishing
                        ? (t.publish_title ?? '')
                        : fill(t.restore_title, { version: restoring?.version ?? '' })
                "
                :cancel="t.keep_editing ?? ''"
                :confirm="
                    busy
                        ? (t.working ?? '')
                        : publishing
                          ? (t.publish_confirm ?? '')
                          : fill(t.restore_confirm, { version: restoring?.version ?? '' })
                "
                :action="publishing ? 'publish-confirm' : 'restore-confirm'"
                :disabled="busy !== ''"
                :problem="problem"
                @confirm="publishing ? publish() : restore()"
                @cancel="
                    publishing = false;
                    restoring = null;
                "
            >
                <p class="mt-1 text-xs" :style="{ color: 'var(--ds-text-secondary)' }">
                    {{ t.publish_sub }}
                </p>
                <div
                    class="mt-3 rounded-lg border p-3 text-xs"
                    :style="{ borderColor: 'var(--ds-border)', background: 'var(--ds-inset-bg)' }"
                >
                    <p class="font-medium">{{ t.publish_bots_title }}</p>
                    <p
                        data-testid="affected-bot"
                        class="mt-1 text-[11px]"
                        :style="{ color: 'var(--ds-text-secondary)' }"
                    >
                        <span class="font-mono">@{{ bot.username }}</span> ·
                        {{ t[`mode_${bot.mode}`] }}
                    </p>
                </div>
                <template v-if="publishing">
                    <p
                        v-if="missingAm > 0"
                        role="status"
                        class="mt-3 rounded-lg border px-3 py-2 text-xs"
                        :style="warn"
                    >
                        {{ fill(t.publish_incomplete, { complete: done.am, total: all.length }) }}
                    </p>
                    <label class="mt-3 block text-xs font-medium" for="menu-note">{{
                        t.note_label
                    }}</label>
                    <input
                        id="menu-note"
                        v-model="note"
                        :maxlength="limits.note"
                        aria-describedby="menu-note-help"
                        class="mt-1 min-h-[44px] w-full rounded-lg border px-3 text-sm"
                        :style="{
                            borderColor: 'var(--ds-border-strong)',
                            background: 'var(--ds-panel-bg)',
                            color: 'var(--ds-text-primary)',
                        }"
                    />
                    <p
                        id="menu-note-help"
                        class="mt-1 text-xs"
                        :style="{ color: 'var(--ds-text-secondary)' }"
                    >
                        {{ t.note_help }}
                    </p>
                </template>
                <p v-else-if="menu.has_draft || unsaved" class="mt-3 text-xs">
                    {{ t.restore_keeps_draft }}
                </p>
            </TelegramDialog>
        </template>
    </TelegramScreen>
</template>
