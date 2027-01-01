<script setup lang="ts">
import { utc, when } from './auditTime';

defineProps<{ at: string; timezone?: string; label: string }>();
</script>

<template>
    <time :datetime="at" :title="label.replace(':time', utc(at))">{{ when(at, timezone) }}</time>
</template>
