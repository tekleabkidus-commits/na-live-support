<script setup lang="ts">
// B5-H14: one number of a widget's place with a button on each side. This is the keyboard's and the thumb's way to do
// what dragging does.
defineProps<{
    name: string;
    value: number;
    less: string;
    greater: string;
    signs?: [string, string];
    canLess: boolean;
    canMore: boolean;
    testid: string;
}>();
defineEmits<{ less: []; more: [] }>();
</script>

<template>
    <div class="rb-step" role="group" :aria-label="name">
        <span class="rb-step-n">{{ name }}</span>
        <button
            type="button"
            :aria-label="less"
            :disabled="!canLess"
            :data-testid="`${testid}-less`"
            @click="$emit('less')"
        >
            <span aria-hidden="true">{{ signs?.[0] ?? '−' }}</span>
        </button>
        <output :data-testid="testid">{{ value }}</output>
        <button
            type="button"
            :aria-label="greater"
            :disabled="!canMore"
            :data-testid="`${testid}-more`"
            @click="$emit('more')"
        >
            <span aria-hidden="true">{{ signs?.[1] ?? '+' }}</span>
        </button>
    </div>
</template>
