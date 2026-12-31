<script setup lang="ts">
// Doc 11 FR-17 (B5-S02 §D C09–C11): why the router did what it did, as numbered steps in plain words with the facts
// under them. Fetched by id through its own SEC-02 door; elision is ABSENCE in the payload (no names map, no
// assigned_to) and the card says "Names hidden" (C11), never a redacted-looking blank.
// Shown in the ticket's timeline and on Doc 15's live floor.
import { computed, onBeforeUnmount, ref, watch } from 'vue';

type RoutingRecord = {
    id: string;
    trigger: string;
    outcome: string;
    strategy: string | null;
    boosts_applied: string[];
    waiting: boolean;
    steps: {
        step: string;
        input: Record<string, unknown>;
        outcome: string;
        sentence?: string | null;
    }[];
    at: string;
    assigned_to?: string | null;
    names?: Record<string, string>;
};

const props = defineProps<{
    ticketId: string;
    recordId: string;
    t: Record<string, string>;
    /** Since when the ticket waits, where the page knows that it still does. An old record alone cannot say. */
    waitingSince?: string;
}>();

const record = ref<RoutingRecord | null>(null);
const failed = ref(false);
watch(
    () => props.recordId,
    async (recordId) => {
        record.value = null;
        failed.value = false;
        try {
            const response = await fetch(`/inbox/t/${props.ticketId}/routing/${recordId}`, {
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) throw new Error(String(response.status));
            const body = (await response.json()) as RoutingRecord;
            if (recordId === props.recordId) record.value = body;
        } catch {
            if (recordId === props.recordId) failed.value = true;
        }
    },
    { immediate: true },
);

function agentName(value: unknown): string {
    if (typeof value !== 'string') return String(value ?? '');
    return record.value?.names?.[value] ?? value;
}
const waits = computed(() => record.value?.outcome === 'waiting' || record.value?.waiting === true);
const title = computed(() => {
    const r = record.value;
    if (r === null) return '';
    if (waits.value) return props.t.record_title_waiting ?? '';
    return typeof r.assigned_to === 'string'
        ? (props.t.record_title_assigned ?? ':name').replace(':name', () =>
              agentName(r.assigned_to),
          )
        : (props.t.record_title_assigned_anon ?? '');
});
/** C09: the second of the decision; C10: how long it has waited since. */
const clock = computed(() =>
    record.value === null
        ? ''
        : new Intl.DateTimeFormat('en-GB', { timeStyle: 'medium' }).format(
              new Date(record.value.at),
          ),
);
const waited = computed(() =>
    !waits.value || props.waitingSince === undefined
        ? null
        : Math.max(0, Math.floor((Date.now() - new Date(props.waitingSince).getTime()) / 60_000)),
);
/** C10: nobody has the skill, so a person must decide. */
const held = computed(
    () =>
        waits.value &&
        (record.value?.steps ?? []).some((step) =>
            ['strategy.skill.hold', 'strategy.skill.none'].includes(
                String(step.input.note_code ?? ''),
            ),
        ),
);
// The code of a sentence is for the server that wrote the sentence; a reader learns nothing from it.
const SILENT = ['note_code', 'note_slots', 'then_code', 'then_slots'];
function fact(value: unknown): string {
    if (Array.isArray(value)) return value.map(agentName).join(',');
    if (value !== null && typeof value === 'object') return JSON.stringify(value);
    return agentName(value);
}
function inputLine(input: Record<string, unknown>): string {
    return Object.entries(input)
        .filter(([key]) => !SILENT.includes(key))
        .map(([key, value]) => `${key}=${fact(value)}`)
        .join(' · ');
}

const copied = ref(false);
let timer: ReturnType<typeof setTimeout> | null = null;
async function copy(): Promise<void> {
    const r = record.value;
    if (r === null) return;
    const lines = r.steps.map(
        (step, i) => `${i + 1}. ${step.sentence ?? step.outcome}\n   ${inputLine(step.input)}`,
    );
    try {
        await navigator.clipboard.writeText(`${title.value} · ${clock.value}\n${lines.join('\n')}`);
        copied.value = true;
        if (timer !== null) clearTimeout(timer);
        timer = setTimeout(() => (copied.value = false), 2_000);
    } catch {
        copied.value = false; // no clipboard here (an insecure address, or the browser said no): the button does not pretend
    }
}
onBeforeUnmount(() => {
    if (timer !== null) clearTimeout(timer);
});
</script>

<template>
    <div
        class="overflow-hidden rounded-lg border text-start"
        :style="{ borderColor: 'var(--ds-border)', background: 'var(--ds-panel-bg)' }"
        data-testid="routing-record-card"
    >
        <p v-if="failed" class="p-3 text-xs" :style="{ color: 'var(--ds-danger-strong)' }">
            ⚠ {{ t.record_load_failed }}
        </p>
        <template v-else-if="record !== null">
            <div
                class="flex flex-wrap items-center gap-2 border-b px-3 py-2"
                :style="{ borderColor: 'var(--ds-border-soft)' }"
            >
                <span
                    class="text-[12.5px] font-semibold"
                    :style="{ color: 'var(--ds-text-primary)' }"
                    data-testid="record-title"
                    >{{ title }}</span
                >
                <span
                    v-if="waited !== null"
                    class="flex-none rounded-full px-2 py-0.5 text-[10.5px] font-semibold"
                    :style="{ background: 'var(--ds-sla-soon-bg)', color: 'var(--ds-sla-soon-fg)' }"
                    data-testid="record-waited"
                    >{{ (t.record_waited ?? '').replace(':minutes', String(waited)) }}</span
                >
                <span
                    v-else
                    class="flex-none font-mono text-[10.5px]"
                    :style="{ color: 'var(--ds-text-muted)' }"
                    >{{ clock }}</span
                >
                <span
                    v-if="!record.names"
                    class="ms-auto inline-flex flex-none items-center gap-1 whitespace-nowrap text-[10.5px]"
                    :style="{ color: 'var(--ds-text-muted)' }"
                    data-testid="record-names-hidden"
                    ><span aria-hidden="true">🔒</span> {{ t.record_names_hidden }}</span
                >
                <button
                    type="button"
                    class="flex-none rounded-md border px-2 py-1 text-[11px] font-semibold"
                    :class="record.names ? 'ms-auto' : ''"
                    :style="{
                        borderColor: 'var(--ds-border)',
                        color: 'var(--ds-text-primary)',
                        background: 'var(--ds-panel-bg)',
                    }"
                    data-testid="record-copy"
                    aria-live="polite"
                    @click="copy"
                >
                    {{ copied ? t.record_copied : t.record_copy }}
                </button>
            </div>
            <ol class="flex flex-col gap-2 p-3">
                <li
                    v-for="(step, index) in record.steps"
                    :key="index"
                    class="flex gap-2.5"
                    :data-record-step="step.step"
                >
                    <span
                        class="w-[18px] flex-none font-mono text-[11px] font-semibold"
                        :style="{ color: 'var(--ds-text-muted)' }"
                        aria-hidden="true"
                        >{{ index + 1 }}</span
                    >
                    <span class="min-w-0">
                        <!-- §14: the localized sentence when the record answers one; the stored prose otherwise -->
                        <span
                            class="block text-[12.5px] leading-relaxed"
                            :style="{ color: 'var(--ds-text-primary)' }"
                            >{{ step.sentence ?? step.outcome }}</span
                        >
                        <span
                            v-if="inputLine(step.input) !== ''"
                            class="mt-0.5 block break-all font-mono text-[10.5px]"
                            :style="{ color: 'var(--ds-text-muted)' }"
                            >{{ inputLine(step.input) }}</span
                        >
                    </span>
                </li>
            </ol>
            <div
                v-if="held || !record.names"
                class="mx-3 mb-3 rounded-md border p-2.5 text-[11.5px] leading-relaxed"
                :style="{
                    borderColor: 'var(--ds-border)',
                    background: 'var(--ds-inset-bg)',
                    color: 'var(--ds-text-secondary)',
                }"
            >
                <p v-if="held" data-testid="record-held-note">{{ t.record_held_note }}</p>
                <p v-if="!record.names" data-testid="record-elision-note">
                    {{ t.record_elision_note }}
                </p>
            </div>
        </template>
    </div>
</template>
