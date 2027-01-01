<script setup lang="ts">
// B7-S17 U04: a tile that cannot be drawn says so in its place, and the other tiles stay.
import { onErrorCaptured, ref } from 'vue';

defineProps<{ broken: string }>();
const failed = ref(false);
onErrorCaptured(() => {
    failed.value = true;
    return false;
});
</script>

<template>
    <div v-if="failed" class="br-count" data-testid="tile-broken">⚠ {{ broken }}</div>
    <slot v-else />
</template>
