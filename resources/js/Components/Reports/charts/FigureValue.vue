<script setup lang="ts">
import { computed } from 'vue';
import { formatValue, say } from '../format';
import type { Cell, ChartCopy, Drill, Head } from '../types';

// One written number. It shows everything it holds when the pointer rests on it (B5-A10), and where the panel may be
// opened it is a button to the list it was counted from (FR-08, BR-06).
const props = defineProps<{
    head: Head;
    cell: Pick<Cell, 'value' | 'n'> | null | undefined;
    copy: ChartCopy;
    drill?: boolean;
    group?: Record<string, string | null>;
    at?: string;
    of?: string;
}>();
const emit = defineEmits<{ drill: [payload: Drill] }>();

const value = computed(() => props.cell?.value ?? null);
const options = computed(() => ({ currency: props.head.currency, locale: props.copy.locale }));
const text = computed(() => formatValue(value.value, props.head.unit, options.value));
const exact = computed(() => {
    if (value.value === null) return props.copy.no_value ?? '';
    const full = formatValue(value.value, props.head.unit, { ...options.value, exact: true });
    const n = props.cell?.n ?? 0;
    return props.head.unit === 'count'
        ? full
        : `${full} · ${say(props.copy.n_words, { count: formatValue(n, 'count', options.value) })}`;
});

function open(): void {
    const payload: Drill = { metric: props.head.key, side: 'value' };
    if (props.group) payload.group = props.group;
    if (props.at) payload.at = props.at;
    emit('drill', payload);
}
</script>

<template>
    <button
        v-if="drill && value !== null"
        type="button"
        class="rc-open"
        :title="exact"
        :aria-label="
            say(copy.open_list, {
                metric: of ? `${of}, ${head.full_label}` : head.full_label,
                value: text,
            })
        "
        @click="open"
    >
        {{ text }}
    </button>
    <span v-else :title="exact"
        ><span :aria-hidden="value === null">{{ text }}</span
        ><span v-if="value === null" class="sr-only">{{ copy.no_value }}</span></span
    >
</template>
