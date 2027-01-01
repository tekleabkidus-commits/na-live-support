<script setup lang="ts">
// B12-S03 — the macro and saved-reply palette (Doc 07 FR-19, Doc 12 FR-14..FR-16).
//
// Personal first, letters matched anywhere in the name, a preview filled from THIS ticket, and an
// insertion that hands words to the reply box and NEVER sends: there is no send in this file.
// The whole of it works from the keyboard; on a phone it is a sheet with the preview one tap away.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
    markLetters,
    previewParts,
    type MacroCard,
    type MacroOffer,
    type MacroRow,
} from '../../../lib/macros';
import { mintIdempotencyKey } from '../../../lib/sendQueue';

const props = defineProps<{
    conversationId: string;
    ticketId: string | null;
    mode: 'reply' | 'note';
    bySlash: boolean; // "/" opened it: what is typed here can still become ordinary text
    early: string; // letters that came before this had the keyboard: the beginning of the search
    t: Record<string, string>;
    xsrf: () => string;
}>();

const emit = defineEmits<{
    /** `typed`: the slash and what followed it, when that goes into the box as ordinary text. */
    (e: 'close', typed: string, elsewhere?: boolean): void;
    (e: 'insert', card: MacroCard): void;
}>();

const query = ref('');
const offer = ref<MacroOffer | null>(null);
const failed = ref(false);
const selected = ref(0);
const cards = ref<Record<string, MacroCard>>({});
const cardFailed = ref(false);
const inserting = ref(false);
const insertFailed = ref(false);
const previewOpen = ref(false); // the phone's second page
const input = ref<HTMLInputElement | null>(null);
const list = ref<HTMLElement | null>(null);
// One key per macro and opening: a second press of Enter counts nothing twice.
const insertionIds: Record<string, string> = {};

const base = computed(() => `/inbox/thread/${props.conversationId}/macros`);
const about = computed(() =>
    props.ticketId === null ? '' : `ticket_id=${encodeURIComponent(props.ticketId)}`,
);
const rows = computed(() => offer.value?.macros ?? []);
const current = computed((): MacroRow | null => rows.value[selected.value] ?? null);
const card = computed((): MacroCard | null =>
    current.value === null ? null : (cards.value[current.value.id] ?? null),
);
const missing = computed(() => card.value?.unresolved ?? []);
const missingTitle = computed(() =>
    (props.t.missing_title ?? '').replace(':name', () => missing.value.join(', ')),
);
const insertWords = computed(() =>
    missing.value.length > 0 ? props.t.insert_and_fill : props.t.insert,
);
const insertShort = computed(() =>
    missing.value.length > 0 ? props.t.insert_and_fill : props.t.insert_short,
);
const nothingTitle = computed(() =>
    offer.value?.total === 0
        ? props.t.none_title
        : (props.t.no_match_title ?? '').replace(':query', () => query.value.trim()),
);
const does = (row: MacroRow, between: string): string =>
    row.actions.map((one) => one.label).join(between);
const groupOf = (row: MacroRow): string =>
    row.scope === 'personal'
        ? (props.t.yours ?? '')
        : row.team === null
          ? (props.t.shared ?? '')
          : (props.t.shared_team ?? '').replace(':team', () => row.team ?? '');
/** Rows keep the server's order (personal first); a heading stands where the group changes. */
const groups = computed(() => {
    const out: { label: string; rows: { row: MacroRow; index: number }[] }[] = [];
    rows.value.forEach((row, index) => {
        const label = groupOf(row);
        const known = out.find((group) => group.label === label);
        if (known) known.rows.push({ row, index });
        else out.push({ label, rows: [{ row, index }] });
    });
    return out;
});
/** The order the eye sees: the arrows follow it. */
const order = computed(() => groups.value.flatMap((group) => group.rows.map((one) => one.index)));

let latest = 0;
let shown = ''; // the words that the list on the screen belongs to
async function search(): Promise<void> {
    const mine = ++latest;
    const words = query.value.trim();
    const answer = await fetch(`${base.value}?q=${encodeURIComponent(words)}`, {
        headers: { Accept: 'application/json' },
    }).catch(() => null);
    const body = answer?.ok ? ((await answer.json().catch(() => null)) as MacroOffer | null) : null;
    if (mine !== latest) return; // a later letter has asked again
    failed.value = body === null;
    if (body !== null) {
        offer.value = body;
        shown = words;
    }
    selected.value = order.value[0] ?? 0;
}
let searchTimer: ReturnType<typeof setTimeout> | null = null;
watch(
    () => props.early,
    (letters) => (query.value = letters),
);
watch(query, (value) => {
    // "/ " is a slash in a sentence, not a search.
    if (props.bySlash && /^\s/.test(value)) {
        emit('close', '/' + value);
        return;
    }
    if (searchTimer) clearTimeout(searchTimer);
    searchTimer = setTimeout(() => void search(), 120);
});

let cardTimer: ReturnType<typeof setTimeout> | null = null;
watch(current, (row) => {
    insertFailed.value = false;
    cardFailed.value = false;
    if (cardTimer) clearTimeout(cardTimer);
    if (row === null || cards.value[row.id]) return;
    cardTimer = setTimeout(() => void loadCard(row.id), 80);
});
async function loadCard(id: string): Promise<void> {
    const answer = await fetch(`${base.value}/${id}?${about.value}`, {
        headers: { Accept: 'application/json' },
    }).catch(() => null);
    const body = answer?.ok ? ((await answer.json().catch(() => null)) as MacroCard | null) : null;
    if (body !== null) cards.value[id] = body;
    else if (current.value?.id === id) cardFailed.value = true;
}

function move(step: 1 | -1): void {
    const at = order.value.indexOf(selected.value);
    const next = order.value[at + step];
    if (next === undefined) return;
    selected.value = next;
    void nextTick(() =>
        list.value?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' }),
    );
}

async function insert(): Promise<void> {
    if (inserting.value) return;
    inserting.value = true;
    insertFailed.value = false;
    try {
        // Enter right after the last letter: the list is still the one before it, and its first row another macro.
        if (shown !== query.value.trim()) {
            if (searchTimer) clearTimeout(searchTimer);
            await search();
        }
        const row = current.value;
        if (row === null || shown !== query.value.trim()) return;
        const answer = await fetch(`${base.value}/${row.id}/insert`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': props.xsrf(),
            },
            body: JSON.stringify({
                insertion_id: (insertionIds[row.id] ??= mintIdempotencyKey()),
                ticket_id: props.ticketId,
            }),
        }).catch(() => null);
        const body = answer?.ok
            ? ((await answer.json().catch(() => null)) as MacroCard | null)
            : null;
        if (body === null) insertFailed.value = true;
        else emit('insert', body);
    } finally {
        inserting.value = false;
    }
}

/** `elsewhere`: the agent has pressed something else on the page, and is not called back from there. */
function close(elsewhere = false): void {
    // What was typed after the slash is not thrown away: it becomes ordinary text.
    emit('close', props.bySlash && query.value !== '' ? '/' + query.value : '', elsewhere);
}
function onKeydown(event: KeyboardEvent): void {
    // The page's own keys (E resolves, Enter opens a row, ⌘Enter sends) are not meant in here.
    const command = event.metaKey || event.ctrlKey;
    if (!(command && event.key.toLowerCase() === 'k')) event.stopPropagation();
    // A letter of an Amharic keyboard is still being composed: Enter and the arrows belong to it.
    if (event.isComposing) return;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        move(event.key === 'ArrowDown' ? 1 : -1);
    } else if (event.key === 'Escape') {
        event.preventDefault();
        close();
    } else if (event.key === 'Enter' && (command || event.target === input.value)) {
        event.preventDefault();
        if (!command) void insert();
    }
}

function edited(card: MacroCard): string {
    const when = card.updated_at === null ? null : new Date(card.updated_at);
    const day =
        when === null || Number.isNaN(when.getTime())
            ? ''
            : new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'long' }).format(when);
    return (props.t.used ?? '')
        .replace(':count', String(card.usage_count))
        .replace(':date', () => day);
}

function onOutside(event: PointerEvent): void {
    const root = document.getElementById('macro-palette');
    const target = event.target as Element | null;
    if (root === null || target === null || root.contains(target)) return;
    if (target.closest('[data-testid="palette-trigger"]') !== null) return; // its own press closes it
    close(true);
}
onMounted(() => {
    query.value = props.early;
    void search();
    void nextTick(() => input.value?.focus());
    document.addEventListener('pointerdown', onOutside);
});
onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', onOutside);
    if (searchTimer) clearTimeout(searchTimer);
    if (cardTimer) clearTimeout(cardTimer);
});
</script>

<template>
    <div
        id="macro-palette"
        data-testid="macro-palette"
        role="dialog"
        :aria-label="t.title"
        class="absolute inset-x-3 bottom-full z-40 mb-1 flex max-h-[60vh] flex-col overflow-hidden rounded-lg border shadow-lg max-md:fixed max-md:inset-x-0 max-md:bottom-0 max-md:mb-0 max-md:max-h-[80vh] max-md:rounded-b-none"
        :style="{ background: 'var(--ds-panel-bg)', borderColor: 'var(--ds-border)' }"
        @keydown="onKeydown"
    >
        <div
            class="flex items-center gap-2 border-b px-3 py-2"
            :class="previewOpen ? 'max-md:hidden' : ''"
            :style="{ borderColor: 'var(--ds-border-soft)' }"
        >
            <span
                aria-hidden="true"
                class="font-mono text-xs"
                :style="{ color: 'var(--ds-text-primary)' }"
                >/</span
            >
            <input
                ref="input"
                v-model="query"
                type="text"
                maxlength="100"
                autocomplete="off"
                role="combobox"
                aria-autocomplete="list"
                aria-expanded="true"
                aria-controls="macro-palette-list"
                :aria-activedescendant="current ? 'macro-row-' + current.id : undefined"
                data-testid="macro-search"
                class="min-w-0 flex-1 bg-transparent text-xs outline-none max-md:min-h-11"
                :style="{ color: 'var(--ds-text-primary)' }"
                :placeholder="t.search"
                :aria-label="t.search"
            />
            <span
                v-if="offer"
                data-testid="macro-count"
                role="status"
                class="text-[11px] tabular-nums"
                :style="{ color: 'var(--ds-text-muted)' }"
                >{{
                    query.trim() === ''
                        ? offer.total
                        : (t.count ?? '')
                              .replace(':matched', String(offer.matched))
                              .replace(':total', String(offer.total))
                }}</span
            >
        </div>

        <p
            v-if="failed"
            data-testid="macro-failed"
            role="alert"
            class="px-4 py-5 text-center text-xs"
            :style="{ color: 'var(--ds-text-secondary)' }"
        >
            {{ t.failed }}
        </p>
        <p
            v-else-if="offer === null"
            role="status"
            class="px-4 py-5 text-center text-xs"
            :style="{ color: 'var(--ds-text-muted)' }"
        >
            {{ t.loading }}
        </p>
        <div
            v-else-if="rows.length === 0"
            :data-testid="offer.total === 0 ? 'macro-none-yet' : 'macro-no-match'"
            class="px-4 py-5 text-center"
        >
            <p class="text-[13px] font-semibold" :style="{ color: 'var(--ds-text-primary)' }">
                {{ nothingTitle }}
            </p>
            <p class="mb-2.5 mt-1 text-xs" :style="{ color: 'var(--ds-text-secondary)' }">
                {{ offer.total === 0 ? t.none_hint : t.no_match_hint }}
            </p>
            <a
                v-if="offer.manage_href"
                :href="offer.manage_href"
                target="_blank"
                rel="noopener"
                data-testid="macro-create"
                class="inline-flex min-h-9 items-center rounded-md px-3 text-[11.5px] font-semibold max-md:min-h-11"
                :style="{ background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' }"
                >{{ offer.total === 0 ? t.create_first : t.create }}</a
            >
        </div>

        <div v-else class="grid min-h-0 flex-1 md:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
            <div
                id="macro-palette-list"
                ref="list"
                role="listbox"
                :aria-label="t.title"
                class="overflow-y-auto pb-2 md:border-e"
                :class="previewOpen ? 'max-md:hidden' : ''"
                :style="{ borderColor: 'var(--ds-border-soft)' }"
            >
                <div
                    v-for="group in groups"
                    :key="group.label"
                    role="group"
                    :aria-label="group.label"
                >
                    <p
                        aria-hidden="true"
                        data-testid="macro-group"
                        class="px-3 pb-1 pt-2 text-[10px] font-semibold uppercase tracking-wider"
                        :style="{ color: 'var(--ds-text-muted)' }"
                    >
                        {{ group.label }}
                    </p>
                    <div
                        v-for="{ row, index } in group.rows"
                        :id="'macro-row-' + row.id"
                        :key="row.id"
                        role="option"
                        data-testid="macro-row"
                        :data-scope="row.scope"
                        :aria-selected="index === selected"
                        class="flex cursor-pointer items-center gap-2 px-3 py-2 text-[12.5px] max-md:min-h-11"
                        :style="
                            index === selected
                                ? {
                                      background: 'var(--ds-accent)',
                                      color: 'var(--ds-accent-contrast)',
                                  }
                                : { color: 'var(--ds-text-primary)' }
                        "
                        @click="selected = index"
                    >
                        <span class="min-w-0 flex-1 truncate" :title="row.name">
                            <template v-for="(part, i) in markLetters(row.name, query)" :key="i"
                                ><b v-if="part.hit" class="underline">{{ part.text }}</b
                                ><template v-else>{{ part.text }}</template></template
                            >
                        </span>
                        <span
                            v-if="row.actions.length > 0"
                            :title="does(row, ' · ')"
                            data-testid="macro-row-does-more"
                            class="shrink-0 text-[10px]"
                            >⚙<span class="sr-only">{{ does(row, ', ') }}</span></span
                        >
                        <span
                            class="shrink-0 rounded border px-1 text-[10px] font-semibold uppercase"
                            :style="{ borderColor: 'currentColor' }"
                            >{{ row.kind === 'saved_reply' ? t.tag_saved : t.tag_macro }}</span
                        >
                    </div>
                </div>
            </div>

            <div
                data-testid="macro-preview"
                class="flex min-h-0 flex-col gap-2 overflow-y-auto p-3"
                :class="previewOpen ? '' : 'max-md:hidden'"
            >
                <div class="flex items-center gap-2 md:hidden">
                    <button
                        type="button"
                        data-testid="macro-preview-back"
                        class="min-h-11 min-w-11 text-base"
                        :aria-label="t.back"
                        @click="previewOpen = false"
                    >
                        ←
                    </button>
                    <span class="truncate text-sm font-semibold">{{ current?.name }}</span>
                </div>
                <p
                    class="text-[10px] font-semibold uppercase tracking-wider"
                    :style="{ color: 'var(--ds-text-muted)' }"
                >
                    {{ t.preview }}
                </p>
                <p v-if="cardFailed" role="alert" class="text-xs">{{ t.failed }}</p>
                <p
                    v-else-if="card === null"
                    role="status"
                    class="text-xs"
                    :style="{ color: 'var(--ds-text-muted)' }"
                >
                    {{ t.loading }}
                </p>
                <template v-else>
                    <p
                        data-testid="macro-preview-text"
                        class="whitespace-pre-wrap break-words rounded-md border px-3 py-2 text-[12.5px] leading-relaxed"
                        :style="{
                            background: 'var(--ds-panel-soft)',
                            borderColor: 'var(--ds-border)',
                            color: 'var(--ds-text-primary)',
                        }"
                    >
                        <template v-for="(part, i) in previewParts(card)" :key="i"
                            ><template v-if="part.kind === 'text'">{{ part.text }}</template
                            ><span
                                v-else
                                class="rounded px-0.5"
                                :data-variable="part.kind"
                                :style="
                                    part.kind === 'missing'
                                        ? {
                                              background: 'var(--ds-warn-bg)',
                                              color: 'var(--ds-warn-text)',
                                          }
                                        : { background: 'var(--ds-inset-bg)' }
                                "
                                >{{ part.text }}</span
                            ></template
                        >
                    </p>
                    <div
                        v-if="missing.length > 0"
                        role="status"
                        data-testid="macro-missing"
                        class="flex gap-2 rounded-md border px-2.5 py-2 text-[11.5px]"
                        :style="{
                            background: 'var(--ds-warn-bg)',
                            borderColor: 'var(--ds-warn-border)',
                            color: 'var(--ds-warn-text)',
                        }"
                    >
                        <span aria-hidden="true">⚠</span>
                        <span>
                            <strong>{{ missingTitle }}</strong>
                            {{ mode === 'note' ? t.missing_hint_note : t.missing_hint }}
                        </span>
                    </div>
                    <ul v-if="Object.keys(card.variables).length > 0" class="flex flex-wrap gap-1">
                        <li
                            v-for="(value, name) in card.variables"
                            :key="name"
                            class="rounded px-1.5 py-0.5 text-[10.5px] font-semibold"
                            :style="
                                value === null
                                    ? {
                                          background: 'var(--ds-warn-bg)',
                                          color: 'var(--ds-warn-text)',
                                      }
                                    : {
                                          background: 'var(--ds-inset-bg)',
                                          color: 'var(--ds-text-secondary)',
                                      }
                            "
                        >
                            {{
                                value === null
                                    ? (t.variable_missing ?? '').replace(':name', String(name))
                                    : name + ' ✓'
                            }}
                        </li>
                    </ul>
                    <!-- FR-14: a macro that does more than write says so, before it is used. -->
                    <div
                        v-if="card.actions.length > 0"
                        data-testid="macro-actions"
                        class="text-[11px]"
                    >
                        <p :style="{ color: 'var(--ds-text-secondary)' }">
                            {{ mode === 'note' ? t.does_not_with_note : t.does_with_send }}
                        </p>
                        <ul v-if="mode === 'reply'" class="mt-1 flex flex-wrap gap-1">
                            <li
                                v-for="action in card.actions"
                                :key="action.label"
                                class="rounded-full border px-2 py-0.5"
                                :data-allowed="action.allowed"
                                :style="{
                                    borderColor: 'var(--ds-border-strong)',
                                    color: action.allowed
                                        ? 'var(--ds-text-primary)'
                                        : 'var(--ds-text-muted)',
                                }"
                            >
                                {{ action.label
                                }}<template v-if="!action.allowed">
                                    — {{ t.not_permitted }}</template
                                >
                            </li>
                        </ul>
                    </div>
                    <p class="text-[11px]" :style="{ color: 'var(--ds-text-muted)' }">
                        {{ current ? groupOf(current) : '' }} · {{ edited(card) }}
                    </p>
                </template>
                <p
                    v-if="insertFailed"
                    role="alert"
                    data-testid="macro-insert-failed"
                    class="text-[11.5px]"
                    :style="{ color: 'var(--ds-danger-strong)' }"
                >
                    {{ t.insert_failed }}
                </p>
                <div class="mt-auto flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        data-testid="macro-insert"
                        class="min-h-9 rounded-md px-3 text-xs font-semibold disabled:opacity-60 max-md:min-h-11"
                        :style="{
                            background: 'var(--ds-accent)',
                            color: 'var(--ds-accent-contrast)',
                        }"
                        :disabled="inserting || current === null"
                        @click="void insert()"
                    >
                        {{ insertWords }}
                    </button>
                    <a
                        v-if="offer.manage_href && missing.length > 0"
                        :href="offer.manage_href"
                        target="_blank"
                        rel="noopener"
                        data-testid="macro-edit"
                        class="inline-flex min-h-9 items-center rounded-md border px-3 text-xs font-semibold max-md:min-h-11"
                        :style="{
                            borderColor: 'var(--ds-border-strong)',
                            color: 'var(--ds-text-primary)',
                        }"
                        >{{ t.edit }}</a
                    >
                    <span
                        v-if="missing.length === 0"
                        class="text-[11px]"
                        :style="{ color: 'var(--ds-text-muted)' }"
                        >{{ t.never_sends }}</span
                    >
                </div>
            </div>
        </div>

        <!-- The phone: the list has the screen, the preview is one tap away. -->
        <div
            v-if="rows.length > 0 && !previewOpen"
            class="flex gap-2 border-t p-3 md:hidden"
            :style="{ borderColor: 'var(--ds-border-soft)' }"
        >
            <button
                type="button"
                data-testid="macro-insert-sheet"
                class="min-h-11 flex-1 rounded-md text-sm font-semibold disabled:opacity-60"
                :style="{ background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' }"
                :disabled="inserting || current === null"
                @click="void insert()"
            >
                {{ insertShort }}
            </button>
            <button
                type="button"
                data-testid="macro-preview-open"
                class="min-h-11 flex-1 rounded-md border text-sm font-semibold"
                :style="{ borderColor: 'var(--ds-border-strong)' }"
                @click="previewOpen = true"
            >
                {{ t.preview_short }}
            </button>
        </div>
        <p
            class="flex gap-3 border-t px-3 py-1.5 text-[10.5px] max-md:hidden"
            :style="{
                borderColor: 'var(--ds-border-soft)',
                background: 'var(--ds-panel-soft)',
                color: 'var(--ds-text-secondary)',
            }"
        >
            <span><kbd class="font-mono">↑↓</kbd> {{ t.key_move }}</span>
            <span><kbd class="font-mono">↵</kbd> {{ t.key_insert }}</span>
            <span
                ><kbd class="font-mono">{{ t.key_escape }}</kbd> {{ t.key_close }}</span
            >
            <span class="ms-auto">{{ t.personal_first }}</span>
        </p>
    </div>
</template>
