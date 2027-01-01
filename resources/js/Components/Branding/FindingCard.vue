<script setup lang="ts">
// Doc 16 BR-02, FR-04 (B7-S12 L05): what is wrong, by how much, and the one press that repairs it. It
// has one button. There is no second one, and the sentence says so.
import type { Finding } from './types';

defineProps<{ finding: Finding; stops: boolean; locked: boolean; noWay?: string }>();
const emit = defineEmits<{ fix: [{ path: string; value: unknown }] }>();
</script>

<template>
    <div
        class="br-find"
        :class="{ stop: stops }"
        :role="stops ? 'alert' : 'note'"
        :data-testid="'finding-' + finding.field"
    >
        <b>{{ finding.title }}</b>
        <p>{{ finding.body }}</p>
        <button
            v-if="finding.fix && !locked"
            type="button"
            class="set-btn sm"
            data-testid="apply-fix"
            @click="emit('fix', { path: finding.fix.path, value: finding.fix.value })"
        >
            {{ finding.fix.label }}
        </button>
        <p v-if="stops && noWay" class="br-noway">{{ noWay }}</p>
    </div>
</template>
