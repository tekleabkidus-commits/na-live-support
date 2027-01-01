<script setup lang="ts">
// B2-S03/B12 (S07 step 14) — the ticket timeline inside the panel: the
// relayed events log, newest first, actor and time on every row (Doc 06
// FR-26 · Doc 17 FR-07). The frame's actor law renders here: humans by
// name, automated events by their CLASS — never a person's name. The
// expander serves the rest of the log on demand ("Show N earlier events").
import { ref, watch } from 'vue';
import RoutingRecordCard from './RoutingRecordCard.vue';

type SmsFacts = { state: string; phone_masked: string; event: string; lane: string };
type TimelineRow = {
    id: string;
    name: string;
    occurred_at: string;
    actor_type: string;
    actor_name: string | null;
    detail: Record<string, string | null | undefined> & { sms?: SmsFacts };
};
// P-TIMELINE-SMS (Doc 14 §9 / NFR-04 / B12-S02, countersigned): the SMS row's chip
// reads the row's LIVE state — queued ◷ · held ☾ · sent ✓ · delivered ✓✓ (a real
// DLR only) · undelivered/failed ! · expired "sent · unconfirmed". The menu case is
// the drawn one: no Edit, no Delete, Copy text — "SMS cannot recall or change a
// sent message". Nothing is greyed out; the channel simply does not offer it.
const smsGlyph: Record<string, string> = {
    queued: '◷',
    held: '☾',
    sending: '◷',
    sent: '✓',
    delivered: '✓✓',
    undelivered: '!',
    failed: '!',
    skipped: '!',
    expired: '✓',
};
function smsChipKey(state: string): string {
    return `sms_chip_${state}`;
}
function copySmsText(row: TimelineRow): void {
    const facts = row.detail.sms;
    if (!facts) return;
    void navigator.clipboard?.writeText(
        `${props.t[smsChipKey(facts.state)] ?? facts.state} · ${facts.phone_masked}`,
    );
}

const props = defineProps<{
    ticketId: string | null;
    t: Record<string, string>;
    refreshTick?: number;
}>();

const emit = defineEmits<{
    // D9/D10: the panel renders system explanations when a system event is
    // the newest thing that happened.
    (e: 'newest', name: string): void;
}>();

const rows = ref<TimelineRow[]>([]);
const total = ref(0);
const expanded = ref(false);

// S11 step 11b (STOP-G, countersigned): the FR-17 expandable — a `ticket.routed` row opens the
// record card (RoutingRecordCard, shared with Doc 15's live floor).
const openRecordId = ref<string | null>(null);
// D6: this panel section can fail ALONE — the state says so and offers the
// retry; the conversation to the left is untouched (the drawn copy's law).
const failed = ref(false);

async function load(all: boolean): Promise<void> {
    if (props.ticketId === null) {
        rows.value = [];
        total.value = 0;
        return;
    }
    failed.value = false;
    let response: Response;
    try {
        response = await fetch(`/inbox/t/${props.ticketId}/timeline` + (all ? '?all=1' : ''), {
            headers: { Accept: 'application/json' },
        });
    } catch {
        failed.value = true;
        return;
    }
    if (!response.ok) {
        failed.value = true;
        return;
    }
    const body = (await response.json()) as { total: number; rows: TimelineRow[] };
    rows.value = body.rows;
    total.value = body.total;
    emit('newest', body.rows[0]?.name ?? '');
}

watch(
    () => [props.ticketId, props.refreshTick] as const,
    () => {
        expanded.value = false;
        void load(false);
    },
    { immediate: true },
);

function kindLabel(name: string): string {
    return props.t['ev_' + name.replace('ticket.', '')] ?? name;
}

function actorLabel(row: TimelineRow): string {
    if (row.actor_name !== null) return row.actor_name;
    return props.t['actor_' + row.actor_type] ?? props.t.actor_system ?? '';
}

function detailLine(row: TimelineRow): string {
    const d = row.detail;
    if (d.old_status && d.new_status) {
        return `${d.old_status} → ${d.new_status}`;
    }
    if ('new_assignee_name' in d || 'old_assignee_name' in d) {
        const from = d.old_assignee_name ?? props.t.unassigned_name ?? '';
        const to = d.new_assignee_name ?? props.t.unassigned_name ?? '';
        return `${from} → ${to}`;
    }
    if (d.old_priority && d.new_priority) {
        return `${d.old_priority} → ${d.new_priority}`;
    }
    if (d.reason) return String(d.reason);
    if (d.subject_source) return String(d.subject_source);
    if (d.source) return String(d.source);
    return '';
}

function timeLabel(iso: string): string {
    const at = new Date(iso);
    const now = new Date();
    const sameDay = at.toDateString() === now.toDateString();
    const clock = new Intl.DateTimeFormat(undefined, {
        hour: '2-digit',
        minute: '2-digit',
    }).format(at);
    if (sameDay) return (props.t.today_at ?? ':time').replace(':time', clock);
    return (
        new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric' }).format(at) +
        ' ' +
        clock
    );
}

function showEarlier(): void {
    expanded.value = true;
    void load(true);
}
</script>

<template>
    <div data-testid="ticket-timeline">
        <p class="mb-1 text-xs" :style="{ color: 'var(--ds-text-muted)' }">
            {{ t.timeline_title }}
        </p>
        <div v-if="failed" data-testid="timeline-failed" class="text-xs">
            <p :style="{ color: 'var(--ds-danger-strong)' }">⚠ {{ t.load_failed }}</p>
            <p :style="{ color: 'var(--ds-text-muted)' }">{{ t.load_failed_hint }}</p>
            <button
                type="button"
                data-testid="timeline-retry"
                class="mt-1 underline"
                :style="{ color: 'var(--ds-text-secondary)' }"
                @click="void load(expanded)"
            >
                {{ t.try_again }}
            </button>
        </div>
        <p
            v-else-if="rows.length === 0"
            class="text-xs"
            :style="{ color: 'var(--ds-text-muted)' }"
            data-testid="timeline-empty"
        >
            {{ t.timeline_empty }}
        </p>
        <ol v-else class="flex flex-col gap-2">
            <li v-for="row in rows" :key="row.id" :data-timeline-event="row.name" class="text-xs">
                <span class="font-semibold">{{ kindLabel(row.name) }}</span>
                <span v-if="detailLine(row) !== ''" :style="{ color: 'var(--ds-text-secondary)' }">
                    · {{ detailLine(row) }}</span
                >
                <!-- P-TIMELINE-SMS (Doc 14 §9/NFR-04/US-02): the SMS row's LIVE chip. The
                     glyph is state-driven — ✓✓ (delivered) ONLY on a real DLR; expired reads
                     "sent · unconfirmed" (a check, never the double). data-sms-state is the
                     zero-inferred-delivered DOM gate's hook. -->
                <span
                    v-if="row.detail.sms"
                    class="ml-1 inline-flex items-center gap-1 rounded px-1.5 text-[11px]"
                    :style="{ background: 'var(--ds-inset-bg)', color: 'var(--ds-text-secondary)' }"
                    data-testid="sms-chip"
                    :data-sms-state="row.detail.sms.state"
                >
                    <span aria-hidden="true" class="font-mono">{{
                        smsGlyph[row.detail.sms.state] ?? ''
                    }}</span>
                    <span>{{ t[smsChipKey(row.detail.sms.state)] ?? row.detail.sms.state }}</span>
                    <span :style="{ color: 'var(--ds-text-muted)' }"
                        >· {{ row.detail.sms.phone_masked }}</span
                    >
                </span>
                <!-- B12-S02: the SMS entry's menu — Copy text only; no Edit, no Delete,
                     nothing greyed (the channel simply does not offer recall). -->
                <span
                    v-if="row.detail.sms"
                    class="ml-1 inline-flex items-center gap-1"
                    :data-sms-menu="row.detail.sms.state"
                >
                    <button
                        type="button"
                        class="text-[11px] underline"
                        :style="{ color: 'var(--ds-text-secondary)' }"
                        data-testid="sms-menu-copy"
                        @click="copySmsText(row)"
                    >
                        {{ t.sms_menu_copy }}
                    </button>
                    <span class="sr-only" data-testid="sms-menu-why">{{ t.sms_menu_why }}</span>
                </span>
                <button
                    v-if="row.name === 'ticket.routed' && typeof row.detail.record_id === 'string'"
                    type="button"
                    class="ml-1 text-xs underline"
                    :style="{ color: 'var(--ds-text-secondary)' }"
                    :data-record-toggle="row.detail.record_id"
                    :aria-expanded="openRecordId === row.detail.record_id"
                    @click="
                        openRecordId =
                            openRecordId === row.detail.record_id
                                ? null
                                : String(row.detail.record_id)
                    "
                >
                    {{ t.record_open }}
                </button>
                <br />
                <span :style="{ color: 'var(--ds-text-muted)' }" data-timeline-actor
                    >{{ actorLabel(row) }} · {{ timeLabel(row.occurred_at) }}</span
                >
                <RoutingRecordCard
                    v-if="
                        ticketId !== null &&
                        row.name === 'ticket.routed' &&
                        openRecordId === row.detail.record_id
                    "
                    class="mt-2"
                    :ticket-id="ticketId"
                    :record-id="String(row.detail.record_id)"
                    :t="t"
                />
            </li>
        </ol>
        <button
            v-if="!expanded && total > rows.length"
            type="button"
            data-testid="timeline-earlier"
            class="mt-1 text-xs underline"
            :style="{ color: 'var(--ds-text-secondary)' }"
            @click="showEarlier"
        >
            {{ (t.show_earlier ?? '').replace(':count', String(total - rows.length)) }}
        </button>
    </div>
</template>
