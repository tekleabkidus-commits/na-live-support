<script setup lang="ts">
// F02/F03: the values of one filter, several at a time, with a search. The list comes from the server and holds only what
// this person may name. A chosen value that no longer exists stays in the list, marked, so it can be taken out (EC-11).
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { knock, wasStopped } from '../shell/doors';
import type { Say } from '../shell/words';
import type { Chosen } from '../shell/ask';

type Choice = { id: string; label: string };

const props = defineProps<{ dimension: string; name: string; chosen: Chosen[]; say: Say }>();
const emit = defineEmits<{ apply: [values: Chosen[]] }>();

const MOST = 50; // ReportFilters::MAX_VALUES
const id = useId();
const q = ref('');
const found = ref<Choice[]>([]);
const state = ref<'loading' | 'ready' | 'failed'>('loading');
const picked = ref<Map<string, Chosen>>(new Map(props.chosen.map((one) => [one.id, one])));
const full = computed(() => picked.value.size >= MOST);

// What was chosen when the list opened stands first, also when the search does not find it.
const first = props.chosen;
const list = computed<(Choice & { deleted?: boolean })[]>(() => [
    ...(q.value === '' ? first : []),
    ...found.value.filter((one) => q.value !== '' || !first.some((had) => had.id === one.id)),
]);

let waiting: ReturnType<typeof setTimeout> | undefined;
let stop: AbortController | null = null;

async function load(): Promise<void> {
    stop?.abort();
    stop = new AbortController();
    state.value = 'loading';
    try {
        const answer = await knock<{ choices: Choice[] }>(
            `/reports/data/choices/${encodeURIComponent(props.dimension)}?q=${encodeURIComponent(q.value)}`,
            { signal: stop.signal },
        );
        found.value = answer.choices;
        state.value = 'ready';
    } catch (error) {
        if (!wasStopped(error)) state.value = 'failed';
    }
}
watch(q, () => {
    clearTimeout(waiting);
    waiting = setTimeout(() => void load(), 200);
});
onMounted(load);
onBeforeUnmount(() => {
    clearTimeout(waiting);
    stop?.abort();
});

function toggle(one: Choice & { deleted?: boolean }): void {
    const next = new Map(picked.value);
    if (next.has(one.id)) next.delete(one.id);
    else if (!full.value) {
        next.set(one.id, {
            dimension: props.dimension,
            id: one.id,
            label: one.label,
            deleted: one.deleted ?? false,
        });
    }
    picked.value = next;
}
</script>

<template>
    <form
        class="rp-values"
        :data-testid="'values-' + dimension"
        @submit.prevent="emit('apply', [...picked.values()])"
    >
        <label class="sr-only" :for="id">{{ say('filter.search', { name }) }}</label>
        <input
            :id="id"
            v-model="q"
            type="search"
            class="rp-in"
            autocomplete="off"
            :placeholder="say('filter.search', { name })"
            data-autofocus
            data-testid="values-search"
        />
        <ul class="rp-values-l" :aria-label="name" :aria-busy="state === 'loading'">
            <li v-for="one in list" :key="one.id">
                <label :class="{ gone: one.deleted }">
                    <input
                        type="checkbox"
                        :checked="picked.has(one.id)"
                        :disabled="full && !picked.has(one.id)"
                        @change="toggle(one)"
                    />
                    <span>{{ one.label }}</span>
                    <em v-if="one.deleted">{{ say('filter.gone') }}</em>
                </label>
            </li>
        </ul>
        <p v-if="state === 'loading' && list.length === 0" class="rp-hint" role="status">
            {{ say('filter.loading') }}
        </p>
        <p v-else-if="state === 'failed'" class="rp-wrong" role="alert">
            {{ say('filter.failed') }}
            <button type="button" class="rp-link" @click="load">{{ say('filter.retry') }}</button>
        </p>
        <p v-else-if="state === 'ready' && list.length === 0" class="rp-hint" role="status">
            {{ say(q === '' ? 'filter.nothing' : 'filter.no_match') }}
        </p>
        <p v-if="full" class="rp-hint">{{ say('filter.most') }}</p>
        <div class="rp-values-f">
            <span aria-live="polite">{{
                picked.size > 0 ? say('filter.selected', { count: picked.size }) : ''
            }}</span>
            <button
                type="button"
                class="rp-btn"
                :disabled="picked.size === 0"
                @click="picked = new Map()"
            >
                {{ say('filter.clear') }}
            </button>
            <button type="submit" class="rp-btn p" data-testid="values-apply">
                {{ say('filter.apply') }}
            </button>
        </div>
    </form>
</template>

<style>
.rp-values-l {
    list-style: none;
    margin: 8px 0 0;
    padding: 0;
    max-height: 260px;
    overflow-y: auto;
}
.rp-values-l label {
    display: flex;
    align-items: center;
    gap: 9px;
    min-height: 32px;
    padding: 4px 6px;
    border-radius: 6px;
    cursor: pointer;
    overflow-wrap: anywhere;
}
.rp-values-l label:hover {
    background: var(--ds-row-hover);
}
.rp-values-l input {
    width: 15px;
    height: 15px;
    flex: none;
    accent-color: var(--ds-accent);
}
.rp-values-l em {
    margin-inline-start: auto;
    font-style: normal;
    font-size: 11px;
    color: var(--ds-warn-text);
}
.rp-values-f {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 10px;
}
.rp-values-f span {
    margin-inline-end: auto;
    color: var(--ds-text-muted);
    font-size: 11.5px;
}
@media (max-width: 639px) {
    .rp-values-l label {
        min-height: 44px;
    }
    .rp-values-l {
        max-height: none;
    }
}
</style>
