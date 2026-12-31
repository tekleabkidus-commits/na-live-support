<script setup lang="ts">
import { copy, type Copy } from './audit';

const props = defineProps<{ t: Copy }>();
const c = copy(props.t, 'common');
const SIGN = '⛨';
</script>

<template>
    <span class="au-chip warn" :title="c('high_hint')" data-testid="shield"
        ><span aria-hidden="true">{{ SIGN }}&nbsp;</span>{{ c('high') }}</span
    >
</template>
