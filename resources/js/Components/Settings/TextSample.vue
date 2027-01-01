<script setup lang="ts">
import { computed } from 'vue';
import { forms, pieces } from './sample';

const props = defineProps<{
    title: string;
    value: string;
    rich?: boolean;
    counted?: boolean;
    language: string;
}>();
const lines = computed(() =>
    forms(props.value, props.counted === true).map((form) => pieces(form, props.rich === true)),
);
</script>

<template>
    <div v-if="value.trim() !== ''" class="sample" data-testid="text-sample">
        <span class="set-muted">{{ title }}</span>
        <p v-for="(line, i) in lines" :key="i" :lang="language">
            <span
                v-for="(piece, j) in line"
                :key="j"
                :class="{ f: piece.filled, b: piece.bold, i: piece.slant, a: piece.link }"
                >{{ piece.text }}</span
            >
        </p>
    </div>
</template>

<style scoped>
.sample {
    display: grid;
    gap: 4px;
    width: 100%;
    padding: 8px 10px;
    border-inline-start: 3px solid var(--ds-border-strong);
    background: var(--ds-inset-bg);
}
.sample p {
    margin: 0;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
.f {
    padding-inline: 4px;
    border-radius: 4px;
    outline: 1px dashed var(--ds-border-strong);
}
.b {
    font-weight: 700;
}
.i {
    font-style: italic;
}
.a {
    text-decoration: underline;
}
</style>
