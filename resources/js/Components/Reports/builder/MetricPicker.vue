<script setup lang="ts">
// B5-H02: the dictionary as something a person searches. Every entry comes with its sentence; which entries are here at
// all was decided by the registry (BoardOffers). Arrow keys walk the list, Enter takes one, Escape goes back.
import { computed, nextTick, onMounted, ref, useId, watch } from 'vue';
import type { Say } from '../shell/words';
import type { Entry } from './types';

const props = defineProps<{ entries: Entry[]; say: Say; pages: Say; chosen?: string }>();
const emit = defineEmits<{ pick: [key: string]; close: [] }>();

const id = useId();
const q = ref('');
const at = ref(0);
const input = ref<HTMLInputElement | null>(null);
const list = ref<HTMLElement | null>(null);

const fold = (text: string): string => text.toLocaleLowerCase().normalize('NFKD');
const written = computed(() =>
    props.entries.map((entry) => ({
        entry,
        name: fold(entry.label),
        all: fold(`${entry.full_label} ${entry.sentence} ${entry.key}`),
    })),
);
/** Every word must be there; an entry that has them in its name stands before one that only mentions them. */
const found = computed(() => {
    const words = fold(q.value).split(/\s+/).filter(Boolean);
    return written.value
        .filter((one) => words.every((word) => one.all.includes(word)))
        .map((one) => ({
            entry: one.entry,
            rank: words.every((word) => one.name.includes(word)) ? 0 : 1,
        }))
        .sort((a, b) => a.rank - b.rank)
        .map((one) => one.entry);
});
watch(q, () => (at.value = 0));

function move(by: number): void {
    if (found.value.length === 0) return;
    at.value = (at.value + by + found.value.length) % found.value.length;
    void nextTick(() =>
        list.value?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' }),
    );
}
function take(): void {
    const entry = found.value[at.value];
    if (entry) emit('pick', entry.key);
}
onMounted(() => input.value?.focus());
</script>

<template>
    <div class="rb-pick" data-testid="metric-picker">
        <div class="rb-search">
            <span aria-hidden="true">⌕</span>
            <input
                ref="input"
                v-model="q"
                type="text"
                role="combobox"
                aria-autocomplete="list"
                aria-expanded="true"
                autocomplete="off"
                :aria-controls="`${id}-list`"
                :aria-activedescendant="found.length ? `${id}-${at}` : undefined"
                :aria-label="say('inspect.search')"
                :placeholder="say('inspect.search')"
                data-testid="metric-search"
                @keydown.down.prevent="move(1)"
                @keydown.up.prevent="move(-1)"
                @keydown.enter.prevent="take"
                @keydown.esc.stop.prevent="emit('close')"
            />
        </div>
        <ul :id="`${id}-list`" ref="list" role="listbox" :aria-label="say('inspect.metric')">
            <li
                v-for="(entry, i) in found"
                :id="`${id}-${i}`"
                :key="entry.key"
                role="option"
                :aria-selected="i === at"
                :data-key="entry.key"
                @pointermove="at = i"
                @click="emit('pick', entry.key)"
            >
                <span class="rb-pick-n"
                    >{{ entry.label }}
                    <span v-if="entry.key === chosen" aria-hidden="true">✓</span></span
                >
                <span class="rb-pick-s">{{ entry.sentence }}</span>
                <span class="rb-pick-f">{{ pages(`family.${entry.family}.name`) }}</span>
            </li>
        </ul>
        <p v-if="found.length === 0" class="rb-hint" role="status">{{ say('inspect.no_match') }}</p>
        <p class="rb-hint">{{ say('inspect.from_dictionary') }}</p>
    </div>
</template>
