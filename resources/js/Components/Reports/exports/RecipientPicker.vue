<script setup lang="ts">
// B5-I07: people and roles of the company as removable tags, with a search under them. Somebody who may not see reports
// can be found, and it is said that they would get nothing.
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import { knock, wasStopped } from '../shell/doors';
import type { Say } from '../shell/words';
import type { Recipient } from './exports';

defineProps<{ say: Say; wrong?: string }>();
const picked = defineModel<Recipient[]>({ required: true });

const id = useId();
const q = ref('');
const found = ref<Recipient[]>([]);
const open = ref(false);
const at = ref(-1);
const failed = ref(false);
const fresh = ref(false); // the list answers what is typed now: Enter never takes a name from the search before
const root = ref<HTMLElement | null>(null);
const input = ref<HTMLInputElement | null>(null);
const free = computed(() =>
    found.value.filter(
        (one) => !picked.value.some((had) => had.kind === one.kind && had.id === one.id),
    ),
);

let timer: ReturnType<typeof setTimeout> | undefined;
let stop: AbortController | null = null;
async function look(): Promise<void> {
    stop?.abort();
    stop = new AbortController();
    try {
        found.value = (
            await knock<{ choices: Recipient[] }>(
                '/reports/schedules/people?q=' + encodeURIComponent(q.value),
                { signal: stop.signal },
            )
        ).choices;
        failed.value = false;
        fresh.value = true;
        at.value = -1;
    } catch (error) {
        if (!wasStopped(error)) failed.value = true;
    }
}
function show(): void {
    if (open.value) return;
    open.value = true;
    void look();
}
watch(q, (words) => {
    if (words !== '') open.value = true;
    fresh.value = false;
    clearTimeout(timer);
    timer = setTimeout(() => void look(), 200);
});
onBeforeUnmount(() => {
    clearTimeout(timer);
    stop?.abort();
});

function pick(one: Recipient | undefined): void {
    if (one === undefined || one.may === false) return;
    picked.value = [...picked.value, one];
    q.value = '';
    input.value?.focus();
    open.value = false; // it covers the buttons; typing, a click or an arrow opens it again
}
function drop(one: Recipient): void {
    picked.value = picked.value.filter((other) => other !== one);
    input.value?.focus();
}
function onKey(event: KeyboardEvent): void {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        show();
        const step = event.key === 'ArrowDown' ? 1 : -1;
        at.value = Math.max(0, Math.min(free.value.length - 1, at.value + step));
    } else if (event.key === 'Enter') {
        event.preventDefault();
        if (open.value && fresh.value) pick(free.value[Math.max(0, at.value)]);
    } else if (event.key === 'Escape' && open.value) {
        event.stopPropagation();
        open.value = false;
    } else if (event.key === 'Backspace' && q.value === '' && picked.value.length > 0) {
        picked.value = picked.value.slice(0, -1);
    }
}
function onFocusOut(event: FocusEvent): void {
    if (!(event.relatedTarget instanceof Node && root.value?.contains(event.relatedTarget)))
        open.value = false;
}
</script>

<template>
    <div ref="root" class="rx-pick" @focusout="onFocusOut">
        <div class="rx-tags" :class="{ wrong: wrong }" @click="input?.focus()">
            <span v-for="one in picked" :key="one.kind + one.id" class="rx-tag">
                {{ one.name }}
                <button
                    type="button"
                    :aria-label="say('editor.remove', { name: one.name })"
                    @click.stop="drop(one)"
                >
                    <span aria-hidden="true">✕</span>
                </button>
            </span>
            <input
                ref="input"
                v-model="q"
                type="text"
                role="combobox"
                autocomplete="off"
                aria-autocomplete="list"
                :aria-expanded="open"
                :aria-controls="id"
                :aria-activedescendant="at >= 0 ? `${id}-${at}` : undefined"
                :aria-label="say('editor.recipients')"
                :aria-invalid="wrong ? 'true' : undefined"
                :placeholder="picked.length === 0 ? say('editor.search') : ''"
                data-testid="recipient-search"
                @focus="show"
                @click="show"
                @keydown="onKey"
            />
        </div>
        <ul
            v-if="open"
            :id="id"
            class="rx-found"
            role="listbox"
            :aria-label="say('editor.recipients')"
        >
            <li
                v-for="(one, n) in free"
                :id="`${id}-${n}`"
                :key="one.kind + one.id"
                role="option"
                :aria-selected="n === at"
                :aria-disabled="one.may === false"
                :class="{ on: n === at, off: one.may === false }"
                data-testid="recipient-choice"
                @mousedown.prevent="pick(one)"
            >
                <span>{{ one.name }}</span>
                <em v-if="one.kind === 'role'">{{
                    say('editor.role', { count: one.people ?? 0 })
                }}</em>
                <em v-else-if="one.may === false">{{ say('editor.no_reports') }}</em>
                <em v-else-if="one.sees">{{ one.sees }}</em>
            </li>
            <li v-if="free.length === 0" class="none" role="presentation">
                {{ say(failed ? 'editor.failed' : 'editor.no_match') }}
            </li>
        </ul>
    </div>
</template>
