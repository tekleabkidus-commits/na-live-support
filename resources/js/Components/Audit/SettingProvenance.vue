<script setup lang="ts">
// Doc 17 FR-07 for Doc 16's rows: "Last changed by Hanna, Jul 12". Asked once for a whole page;
// each row draws its own line.
import { computed } from 'vue';
import AuditTime from './AuditTime.vue';
import { copy, type Copy } from './audit';
import './timeline.css';

export type Provenance = Record<string, { by: string | null; actor_type: string; at: string }>;

const props = defineProps<{ setting: string; lines: Provenance; t: Copy }>();
const h = copy(props.t, 'history');
const c = copy(props.t, 'common');
const line = computed(() => props.lines[props.setting]);
/** The sentence around the time, so that the time can be an element of its own. */
const parts = computed(() => {
    const name = line.value?.by ?? copy(props.t, 'actor')(line.value?.actor_type ?? 'unknown');
    return h('last_changed', { name }).split(':time');
});
</script>

<template>
    <p class="au-provenance" :data-provenance="setting">
        <template v-if="line"
            >{{ parts[0] }}<AuditTime :at="line.at" :label="c('utc')" />{{ parts[1] }}</template
        >
        <template v-else>{{ h('never_changed') }}</template>
    </p>
</template>
