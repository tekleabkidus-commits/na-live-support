<script setup lang="ts">
import { computed } from 'vue';
import SeriesMark from './SeriesMark.vue';
import FigureValue from './FigureValue.vue';
import type { ChartCopy, Drill, Head } from '../types';

// The figures at one place of the time axis. Read-only while the pointer moves; once it is kept open its numbers can be
// pressed (FR-08).
export interface TipLine {
    key: string;
    name: string;
    note?: string;
    head: Head;
    cell: { value: number | null; n: number };
    slot?: number;
    earlier?: boolean;
    group?: Record<string, string | null>;
    at?: string;
}

const props = defineProps<{
    title: string;
    lines: TipLine[];
    copy: ChartCopy;
    x: number;
    width: number;
    pinned: boolean;
    drill?: boolean;
}>();
defineEmits<{ drill: [payload: Drill]; close: [] }>();

const right = computed(() => props.x > props.width / 2);
const place = computed(() =>
    right.value ? { right: `${props.width - props.x + 10}px` } : { left: `${props.x + 10}px` },
);
</script>

<template>
    <div class="point-tip" :class="{ 'is-pinned': pinned }" :style="place">
        <div class="head">
            <span>{{ title }}</span>
            <button v-if="pinned" type="button" :aria-label="copy.close" @click="$emit('close')">
                <span aria-hidden="true">✕</span>
            </button>
        </div>
        <div v-for="line in lines" :key="line.key" class="line">
            <SeriesMark
                v-if="line.slot !== undefined"
                :slot-index="line.slot"
                :earlier="line.earlier"
            />
            <span class="what"
                >{{ line.name }}<small v-if="line.note">{{ line.note }}</small></span
            >
            <span class="rc-num">
                <FigureValue
                    :head="line.head"
                    :cell="line.cell"
                    :copy="copy"
                    :drill="drill && pinned && !line.earlier"
                    :group="line.group"
                    :at="line.at"
                    :of="`${line.name}, ${title}`"
                    @drill="$emit('drill', $event)"
                />
            </span>
        </div>
    </div>
</template>

<style scoped>
.point-tip {
    position: absolute;
    top: 6px;
    z-index: 3;
    min-width: 130px;
    max-width: min(270px, 70%);
    padding: 8px 10px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 8px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font-size: 11px;
    line-height: 1.45;
    pointer-events: none;
}
.is-pinned {
    pointer-events: auto;
}
.head {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 4px;
    font-weight: 600;
}
.head button {
    position: relative;
    border: 0;
    padding: 0 2px;
    background: none;
    color: var(--ds-text-muted);
    font: inherit;
    cursor: pointer;
}
.head button::after {
    content: '';
    position: absolute;
    inset: -8px;
}
.head button:focus-visible {
    outline: 2px solid var(--ds-focus-ring);
}
.line {
    display: flex;
    align-items: center;
    gap: 7px;
    padding: 1px 0;
}
.what {
    flex: 1;
    min-width: 0;
    color: var(--ds-text-secondary);
    overflow-wrap: anywhere;
}
.what small {
    display: block;
    font-size: 10px;
    color: var(--ds-text-muted);
}
</style>
