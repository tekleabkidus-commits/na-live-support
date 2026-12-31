<script setup lang="ts">
// An id in monospace that copies on a press (Doc 17 section 9). Long ones show their end, which
// is the part that differs.
import { computed, ref } from 'vue';
import { copy, type Copy } from './audit';

const props = defineProps<{ value: string; t: Copy; whole?: boolean }>();
const c = copy(props.t, 'common');
const copied = ref(false);
const shown = computed(() =>
    props.whole || props.value.length <= 16 ? props.value : '…' + props.value.slice(-12),
);

async function put(): Promise<void> {
    await navigator.clipboard?.writeText(props.value).catch(() => undefined);
    copied.value = true;
    window.setTimeout(() => (copied.value = false), 1500);
}
</script>

<template>
    <button type="button" class="au-id" :title="value" @click="put">
        <span class="au-mono">{{ shown }}</span
        ><span class="sr-only">{{ c('copy') }}</span
        ><span aria-hidden="true">{{ copied ? ' ✓' : ' ⧉' }}</span
        ><span class="sr-only" role="status">{{ copied ? c('copied') : '' }}</span>
    </button>
</template>
