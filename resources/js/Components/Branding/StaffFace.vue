<script setup lang="ts">
// A colleague: their picture if they put one up, their initials if not. The name stands beside it
// everywhere, so the picture itself says nothing to a screen reader.
import { computed, ref } from 'vue';
import { faceOf, initialsOf } from './faces';

const props = withDefaults(defineProps<{ user: string | null; name?: string; size?: number }>(), {
    name: '',
    size: 24,
});
const away = ref(false);
const src = computed(() => (away.value ? null : faceOf(props.user)));
</script>

<template>
    <span
        class="face"
        aria-hidden="true"
        :style="{ inlineSize: size + 'px', blockSize: size + 'px', fontSize: size * 0.42 + 'px' }"
        ><img v-if="src" :src="src" alt="" @error="away = true" /><template v-else>{{
            initialsOf(name)
        }}</template></span
    >
</template>

<style>
.face {
    display: inline-flex;
    flex: none;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    border-radius: 50%;
    background: var(--ds-row-hover);
    font-weight: 600;
}
.face img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
</style>
