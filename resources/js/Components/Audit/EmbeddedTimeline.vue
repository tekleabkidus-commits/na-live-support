<script setup lang="ts">
// Doc 17 FR-07, US-05: the history of one object inside its own screen, the same everywhere. A
// sensitive entry is one line that says so; what a person may not even know of is not sent.
import { onMounted, ref } from 'vue';
import AuditTime from './AuditTime.vue';
import EntryDetails from './EntryDetails.vue';
import TracePanel from './TracePanel.vue';
import VisibilityShield from './VisibilityShield.vue';
import ActorChip from './ActorChip.vue';
import { copy, door, type Copy, type ElidedEntry, type Entry } from './audit';
import { day } from './auditTime';
import './timeline.css';

const props = defineProps<{
    type: 'customer' | 'ticket' | 'role' | 'user' | 'kb_article';
    id: string;
    t: Copy;
    heading?: boolean;
}>();
const h = copy(props.t, 'history');
const c = copy(props.t, 'common');

const entries = ref<(Entry | ElidedEntry)[]>([]);
const next = ref<string | null>(null);
const state = ref<'loading' | 'ready' | 'more' | 'error'>('loading');
const open = ref<Set<string>>(new Set());
const trace = ref<string | null>(null);

async function load(more = false): Promise<void> {
    state.value = more ? 'more' : 'loading';
    const base = `/admin/history/${props.type}/${props.id}`;
    const answer = await door('GET', base + (more && next.value ? '?cursor=' + next.value : ''));
    if (!answer.ok) {
        state.value = 'error';
        return;
    }
    const page = answer.json as unknown as {
        entries: (Entry | ElidedEntry)[];
        next: string | null;
    };
    entries.value = more ? [...entries.value, ...page.entries] : page.entries;
    next.value = page.next;
    state.value = 'ready';
}
onMounted(() => load());

function toggle(id: string): void {
    const now = new Set(open.value);
    if (!now.delete(id)) now.add(id);
    open.value = now;
}
</script>

<template>
    <section class="au-history" :aria-label="h('title')" data-testid="embedded-timeline">
        <h3 v-if="heading">{{ h('title') }}</h3>
        <p v-if="state === 'loading'" role="status" class="au-muted">{{ c('loading') }}</p>
        <p v-else-if="state === 'error'" role="alert">
            {{ c('error') }}
            <button type="button" class="au-link" @click="load()">{{ c('retry') }}</button>
        </p>
        <p v-else-if="entries.length === 0" class="au-muted" data-testid="history-empty">
            {{ h('empty') }}
        </p>
        <ol v-else>
            <li v-for="(entry, index) in entries" :key="entry.elided ? 'elided' + index : entry.id">
                <p v-if="entry.elided" class="au-elided" data-testid="history-elided">
                    <span aria-hidden="true">⛨ </span>{{ h('elided_on', { day: day(entry.at) }) }}
                </p>
                <template v-else>
                    <p class="au-line">
                        <b>{{ entry.phrase }}</b>
                        <ActorChip :actor="entry.actor" :behalf="entry.behalf" :t="t" />
                        <span class="au-muted"><AuditTime :at="entry.at" :label="c('utc')" /></span>
                        <VisibilityShield v-if="entry.high" :t="t" />
                    </p>
                    <p v-if="entry.reason && !open.has(entry.id)" class="au-muted">
                        {{ entry.reason }}
                    </p>
                    <p class="au-line">
                        <button
                            type="button"
                            class="au-link"
                            :aria-expanded="open.has(entry.id)"
                            @click="toggle(entry.id)"
                        >
                            {{ open.has(entry.id) ? h('hide_change') : h('show_change') }}
                        </button>
                        <button
                            v-if="open.has(entry.id)"
                            type="button"
                            class="au-link"
                            data-testid="history-trace"
                            @click="trace = entry.id"
                        >
                            {{ h('same_request') }}
                        </button>
                    </p>
                    <EntryDetails v-if="open.has(entry.id)" :entry="entry" :t="t" />
                </template>
            </li>
        </ol>
        <button
            v-if="next && (state === 'ready' || state === 'more')"
            type="button"
            class="au-link"
            :disabled="state === 'more'"
            data-testid="history-older"
            @click="load(true)"
        >
            {{ h('older') }}
        </button>
        <TracePanel
            v-if="trace !== null"
            :url="`/admin/history/${type}/${id}/${trace}/trace`"
            :t="t"
            @close="trace = null"
        />
    </section>
</template>
