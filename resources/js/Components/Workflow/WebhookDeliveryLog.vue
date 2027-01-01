<script setup lang="ts">
// Doc 12 SEC-02 / EC-13 — what became of the messages to one webhook destination, newest first (C-05 cursor).
// Read on opening and on "Refresh"; nothing here asks again by itself.
import { onMounted, ref, watch } from 'vue';
import WorkflowRefusal from './WorkflowRefusal.vue';
import { tr } from './workflowApi';

type Delivery = {
    id: string;
    test: boolean;
    rule_id: string | null;
    rule_name: string | null;
    execution_id: string | null;
    state: 'queued' | 'delivered' | 'abandoned';
    attempts: number;
    status_code: number | null;
    error: string | null;
    next_attempt_at: string | null;
    created_at: string;
    ended_at: string | null;
};
const props = defineProps<{
    copy: Record<string, unknown>;
    destination: { id: string; name: string };
    maxAttempts: number;
    when: (iso: string | null) => string;
    why: (word: string) => string;
}>();
// eslint-disable-next-line @typescript-eslint/no-explicit-any
const w = (props.copy as any).webhooks;
const rows = ref<Delivery[]>([]);
const next = ref<string | null>(null);
const state = ref('');
const loading = ref(false);
const failed = ref(false);
const loaded = ref(false);
let asked = 0;

async function load(more: boolean): Promise<void> {
    const mine = ++asked; // an older answer that comes late is not shown
    loading.value = true;
    failed.value = false;
    const query = new URLSearchParams({ limit: '25' });
    if (state.value) query.set('state', state.value);
    if (more && next.value) query.set('cursor', next.value);
    try {
        const response = await fetch(
            `/admin/workflow/webhook-destinations/${props.destination.id}/deliveries?${query}`,
            { headers: { Accept: 'application/json' } },
        );
        if (!response.ok) throw new Error(String(response.status));
        const page = (await response.json()) as { data: Delivery[]; next_cursor: string | null };
        if (mine !== asked) return;
        rows.value = more ? [...rows.value, ...page.data] : page.data;
        next.value = page.next_cursor;
        loaded.value = true;
    } catch {
        if (mine === asked) failed.value = true;
    }
    if (mine === asked) loading.value = false;
}
function result(d: Delivery): string {
    if (d.state === 'delivered') return w.log_delivered;
    if (d.state === 'abandoned') return w.log_abandoned;
    return d.attempts > 0 ? tr(w.retrying, { when: props.when(d.next_attempt_at) }) : w.waiting;
}
function answer(d: Delivery): string {
    if (d.error) return props.why(d.error);
    return d.status_code ? `HTTP ${d.status_code}` : '—';
}
onMounted(() => load(false));
watch(state, () => load(false));
defineExpose({ refresh: () => load(false) });
</script>

<template>
    <section
        class="bo-card wh-log"
        data-testid="wf-webhook-log"
        :aria-busy="loading"
        :aria-label="tr(w.log_title, { name: destination.name })"
    >
        <div class="ct">
            <span>{{ tr(w.log_title, { name: destination.name }) }}</span>
            <span class="n">{{ w.log_note }}</span>
        </div>
        <div class="wh-log-bar">
            <label class="bo-hint"
                >{{ w.log_filter }}
                <select v-model="state" class="bo-sel" data-testid="wf-webhook-log-filter">
                    <option value="">{{ w.log_all }}</option>
                    <option value="queued">{{ w.log_queued }}</option>
                    <option value="delivered">{{ w.log_delivered }}</option>
                    <option value="abandoned">{{ w.log_abandoned }}</option>
                </select></label
            >
            <button
                type="button"
                class="bo-btn sm"
                data-testid="wf-webhook-log-refresh"
                @click="load(false)"
            >
                {{ w.log_refresh }}
            </button>
        </div>
        <WorkflowRefusal :text="failed ? w.log_failed : ''" />
        <p v-if="loaded && rows.length === 0" class="bo-empty" data-testid="wf-webhook-log-empty">
            {{ w.log_empty }}
        </p>
        <div v-if="rows.length" class="wh-log-scroll" tabindex="0" role="region">
            <table class="wh-log-table">
                <thead>
                    <tr>
                        <th scope="col">{{ w.col_when }}</th>
                        <th scope="col">{{ w.col_what }}</th>
                        <th scope="col">{{ w.col_state }}</th>
                        <th scope="col">{{ w.col_tries }}</th>
                        <th scope="col">{{ w.col_answer }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="d in rows" :key="d.id" :data-delivery-row="d.id">
                        <td class="num">{{ when(d.created_at) }}</td>
                        <td>
                            <span v-if="d.test" class="bo-chip">{{ w.what_test }}</span>
                            <template v-else>
                                <a
                                    v-if="d.rule_id && d.rule_name"
                                    class="bo-link"
                                    :href="`/admin/workflow/rules/${d.rule_id}`"
                                    >{{ d.rule_name }}</a
                                >
                                <span v-else>{{ w.what_rule_gone }}</span>
                                <template v-if="d.rule_id && d.execution_id">
                                    ·
                                    <a
                                        class="bo-link"
                                        :href="`/admin/workflow/rules/${d.rule_id}/executions/${d.execution_id}`"
                                        >{{ w.open_run }}</a
                                    >
                                </template>
                            </template>
                        </td>
                        <td :data-testid="`wf-delivery-state-${d.id}`" :class="d.state">
                            <span aria-hidden="true">{{
                                d.state === 'delivered' ? '✓' : d.state === 'abandoned' ? '✕' : '◔'
                            }}</span>
                            {{ result(d) }}
                        </td>
                        <td class="num">
                            {{
                                d.test
                                    ? tr(w.tries_test, { n: d.attempts })
                                    : tr(w.tries, { n: d.attempts, max: maxAttempts })
                            }}
                        </td>
                        <td>{{ answer(d) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <button
            v-if="next"
            type="button"
            class="bo-btn sm wh-more"
            data-testid="wf-webhook-log-more"
            @click="load(true)"
        >
            {{ w.log_more }}
        </button>
    </section>
</template>

<style>
.wh-log-bar {
    display: flex;
    gap: 8px;
    align-items: center;
    flex-wrap: wrap;
    padding: 10px 12px;
}
.wh-log-scroll {
    overflow-x: auto;
}
.wh-log-scroll:focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: -2px;
}
.wh-log-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 12px;
}
.wh-log-table th {
    text-align: start;
    font-size: 10px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.07em;
    color: var(--ds-text-label);
    background: var(--ds-panel-soft);
    padding: 8px 12px;
    white-space: nowrap;
}
.wh-log-table td {
    padding: 8px 12px;
    border-block-start: 1px solid var(--ds-border-soft);
    vertical-align: top;
}
.wh-log-table .num {
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
.wh-log-table .delivered {
    color: var(--ds-success-text);
}
.wh-log-table .abandoned {
    color: var(--ds-danger-text);
}
.wh-more {
    margin: 10px 12px;
}
</style>
