<script setup lang="ts">
// Doc 17 FR-13, section 9: sign, word and color together; never the color alone.
import { copy, type Copy, type DayState } from './audit';

const props = defineProps<{ state: DayState['state']; t: Copy }>();
const c = copy(props.t, 'common');
const SIGNS = { sealed: '✓', pending: '◷\uFE0E', mismatch: '✕' };
const LOOKS = { sealed: 'ok', pending: '', mismatch: 'bad' };
</script>

<template>
    <span class="au-chip" :class="LOOKS[state]" :data-seal="state"
        ><span aria-hidden="true">{{ SIGNS[state] }}&nbsp;</span>{{ c(state) }}</span
    >
</template>
