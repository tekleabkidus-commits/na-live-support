<script setup lang="ts">
// B5-I05: what is being made, beside the page and never in its way. The page can be left; the bell rings at the end.
import { computed, ref, watch } from 'vue';
import type { Say } from '../shell/words';
import ExportRowItem from './ExportRowItem.vue';
import { unfinished, type ExportItem } from './exports';

const props = defineProps<{
    items: ExportItem[];
    lost: boolean;
    busy: boolean;
    say: Say;
    canExport: boolean;
}>();
const emit = defineEmits<{
    retry: [item: ExportItem, withoutPeople: boolean];
    dismiss: [item: ExportItem];
}>();

const running = computed(() => props.items.some(unfinished));
// Said once when something ends, politely; the percentage is never read aloud by itself.
const said = ref('');
watch(
    () => props.items.map((one) => [one.id, one.state] as const),
    (now, before) => {
        for (const [id, state] of now) {
            const was = before.find(([other]) => other === id)?.[1];
            if (was === state || (was !== 'queued' && was !== 'running')) continue;
            const name = props.items.find((one) => one.id === id)?.name ?? '';
            if (state === 'done') said.value = props.say('drawer.announce_ready', { name });
            if (state === 'failed' || state === 'refused')
                said.value = props.say('drawer.announce_failed', { name });
        }
    },
);
</script>

<template>
    <section class="rx-drawer" :aria-label="say('drawer.title')" data-testid="export-progress">
        <header>
            <h3>{{ say('drawer.title') }}</h3>
            <a href="/reports/exports" class="rp-link">{{ say('drawer.all') }}</a>
        </header>
        <ExportRowItem
            v-for="one in items"
            :key="one.id"
            :item="one"
            :say="say"
            :can-export="canExport"
            :busy="busy"
            short
            @retry="(without) => emit('retry', one, without)"
            @dismiss="emit('dismiss', one)"
        />
        <p v-if="lost" class="rx-drawer-n" role="status">{{ say('drawer.lost') }}</p>
        <p v-else-if="running" class="rx-drawer-n">{{ say('drawer.leave') }}</p>
        <p class="sr-only" aria-live="polite">{{ said }}</p>
    </section>
</template>
