<script setup lang="ts">
// Doc 17 FR-08, SS-02, SEC-06: everything one request did, oldest first, and an honest count of
// what this reader may not see of it.
import { onMounted, ref } from 'vue';
import ActorChip from './ActorChip.vue';
import AuditDialog from './AuditDialog.vue';
import AuditTime from './AuditTime.vue';
import EntryDetails from './EntryDetails.vue';
import VisibilityShield from './VisibilityShield.vue';
import { copy, door, objectName, type Copy, type Entry } from './audit';

const props = defineProps<{ url: string; t: Copy; timezone?: string }>();
const emit = defineEmits<{ close: [] }>();
const s = copy(props.t, 'trace');
const c = copy(props.t, 'common');
const kind = (type: string): string => copy(props.t, 'object')(type) || type;

const entries = ref<Entry[]>([]);
const hidden = ref(0);
const more = ref(0);
const state = ref<'loading' | 'ready' | 'error'>('loading');

async function load(): Promise<void> {
    state.value = 'loading';
    const answer = await door('GET', props.url);
    entries.value = (answer.json.entries as Entry[] | undefined) ?? [];
    hidden.value = Number(answer.json.hidden ?? 0);
    more.value = Number(answer.json.more ?? 0);
    state.value = answer.ok ? 'ready' : 'error';
}
onMounted(load);
</script>

<template>
    <AuditDialog :title="s('title')" :close-label="c('close')" side @close="emit('close')">
        <p class="au-muted">{{ s('sub') }}</p>
        <p v-if="state === 'loading'" role="status">{{ c('loading') }}</p>
        <p v-else-if="state === 'error'" role="alert" class="au-refuse">
            {{ c('error') }}
            <button type="button" class="au-link" @click="load">{{ c('retry') }}</button>
        </p>
        <template v-else>
            <p v-if="entries.length === 0">{{ s('empty') }}</p>
            <ol class="au-trace" data-testid="trace-entries">
                <li v-for="entry in entries" :key="entry.id">
                    <p class="au-line">
                        <AuditTime :at="entry.at" :timezone="timezone" :label="c('utc')" />
                        <ActorChip :actor="entry.actor" :behalf="entry.behalf" :t="t" />
                        <VisibilityShield v-if="entry.high" :t="t" />
                    </p>
                    <p>
                        <b>{{ entry.phrase }}</b> · {{ kind(entry.object.type) }}
                        {{ objectName(entry.object) }}
                    </p>
                    <EntryDetails :entry="entry" :t="t" />
                </li>
            </ol>
            <p v-if="more > 0" class="au-muted">{{ s('more', { count: more }) }}</p>
            <p v-if="hidden > 0" class="au-absent" data-testid="trace-hidden">
                {{ hidden === 1 ? s('hidden_one') : s('hidden', { count: hidden }) }}
            </p>
        </template>
    </AuditDialog>
</template>
