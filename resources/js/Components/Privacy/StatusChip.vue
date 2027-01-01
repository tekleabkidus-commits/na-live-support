<script setup lang="ts">
import { copy, type Copy } from '../Audit/audit';

const props = defineProps<{ status: string; t: Copy; group?: string }>();
const s = copy(props.t, props.group ?? 'status');
const LOOKS: Record<string, string> = {
    completed: 'ok',
    ready: 'ok',
    done: 'ok',
    requested: 'warn',
    approved: 'warn',
    running: 'warn',
    queued: 'warn',
    failed: 'bad',
};
</script>

<template>
    <span class="bo-chip" :class="LOOKS[status]">{{ s(status) }}</span>
</template>
