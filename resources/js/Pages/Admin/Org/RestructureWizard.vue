<script setup lang="ts">
// Doc 11 FR-18 (S11 step 13) — the DELETE WIZARDS (B5-S10 J16–J21; tokens only). The page
// renders what the step-10 JSON doors answer — inventory, choices, confirmation, progress all
// come from ONE truth (the doors); the typed confirmation is the SERVER'S phrase (AC-07), and
// a stale phrase surfaces the door's own refusal. §13: a stepped form — the step heading is
// focused on every change and the progress list is a polite live region. 375: steps 1 and 3
// are executable per the ALREADY-FILED v3 deviation (B5-S00-checklist-v3 66-72/253/258,
// B5-S11-closing-audit-v2 L10 — cited, not re-filed); steps 2/4 reuse the same step chrome.
import StopButton from '@/Components/Backoffice/StopButton.vue';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import '../../../Components/Org/org.css';

type MoveTarget = { id: string; name: string; department_id: string; department: string };
type Check = { ok: boolean; reason: string | null };
type RefRow = { id: string; name: string };
type Inventory = {
    target: Record<string, unknown>;
    rules: RefRow[];
    bots: { id: string; name: string; tag: string }[];
    sla_policies: RefRow[];
    views: { count: number; items: { id: string; name: string | null; redacted: boolean }[] };
    tickets: { open: number; total: number };
    checks: Record<string, Check>;
    queues?: { id: string; name: string; is_rg: boolean; is_active: boolean; open: number }[];
    choices: Record<string, unknown>;
    confirmation: string;
    blocked: string | null;
};
const selectStyle = {
    borderColor: 'var(--ds-border-strong)',
    background: 'var(--ds-panel-bg)',
    color: 'var(--ds-text-primary)',
};
type Progress = { chunk: number; chunk_total: number; moved: number; state: string };

const props = defineProps<{
    can: Record<string, boolean>;
    copy: Record<string, unknown>;
    kind: 'queue' | 'department';
    target: { id: string; name: string; department_id?: string; is_rg?: boolean };
    targets: MoveTarget[];
}>();

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const t = (props.copy as any).wizard;
const step = ref(1);
const inv = ref<Inventory | null>(null);
const loadFailed = ref(false);
const partialAccepted = ref(false);
const targetQueueId = ref('');
const rgQueueId = ref('');
const ruleChoice = ref<Record<string, string>>({}); // rule id -> target queue id | 'off'
const queueChoice = ref<Record<string, string>>({}); // B5-J18: a queue of the department -> its own target
const slaChoice = ref<Record<string, string>>({});
const typed = ref('');
const postError = ref('');
const staleTo = ref('');
const progress = ref<Progress | null>(null);
const posting = ref(false);
const heading = ref<HTMLElement | null>(null);
const shown = ref<string | null>(null);
let poller: number | null = null;

const doorBase = computed(() =>
    props.kind === 'queue'
        ? `/org/queues/${props.target.id}/delete`
        : `/org/departments/${props.target.id}/delete`,
);
const wizardName = computed(() => (props.kind === 'queue' ? 'delete_queue' : 'delete_department'));
const failedChecks = computed(() =>
    Object.entries(inv.value?.checks ?? {}).filter(([, c]) => !c.ok),
);
const rgRequired = computed(() => {
    const choice = inv.value?.choices?.replacement_rg_queue_id as
        { required?: boolean } | undefined;
    return choice?.required === true;
});
// The server's own answer: closed tickets need a new home too, so the open count is not enough.
const needsTarget = computed(() => {
    const choice = inv.value?.choices?.target_queue_id as { required?: boolean } | undefined;
    return choice?.required === true;
});
const step2Ready = computed(
    () =>
        (!needsTarget.value || targetQueueId.value !== '') &&
        (!rgRequired.value || rgQueueId.value !== '') &&
        // R-05: with no tickets there is no common target, so every rule and policy is asked for its own.
        (targetQueueId.value !== '' ||
            [...(inv.value?.rules ?? []), ...(inv.value?.sla_policies ?? [])].every(
                (one) => (ruleChoice.value[one.id] ?? slaChoice.value[one.id] ?? '') !== '',
            )),
);
const off = (choice: Record<string, string>, rows: RefRow[]): RefRow[] =>
    rows.filter((row) => choice[row.id] === 'off');
const offRules = computed(() => off(ruleChoice.value, inv.value?.rules ?? []));
const repointRules = computed(() => (inv.value?.rules.length ?? 0) - offRules.value.length);
const offPolicies = computed(() => off(slaChoice.value, inv.value?.sla_policies ?? []));
const repointPolicies = computed(
    () => (inv.value?.sla_policies.length ?? 0) - offPolicies.value.length,
);
/** Each queue of a department with the queue its tickets go to; the special queue has its own question. */
const queueMoves = computed(() =>
    (inv.value?.queues ?? [])
        .filter((queue) => !queue.is_rg)
        .map((queue) => ({ ...queue, to: queueChoice.value[queue.id] ?? '' })),
);
const nameOf = (id: string): string => props.targets.find((q) => q.id === id)?.name ?? '';
const back = computed(() =>
    props.kind === 'queue'
        ? `/admin/organization?tab=queues&open=${props.target.id}`
        : `/admin/organization?open=${props.target.id}`,
);
const stepsBefore = computed<string[]>(() => {
    if (progress.value?.state !== 'running' && progress.value?.state !== 'done') return [];
    return [
        ...((inv.value?.rules.length ?? 0) > 0 ? [t.progress_rules] : []),
        ...((inv.value?.sla_policies.length ?? 0) > 0 ? [t.progress_refs] : []),
    ];
});
/** B5-J16 step 3: every consequence in a sentence of its own, with the names of what stops working. */
const happens = computed<string[]>(() => {
    const one = (text: string, text_one: string, count: number): string =>
        tr(count === 1 ? text_one : text, { count });
    const out = queueMoves.value
        .filter((queue) => queue.to !== '' && queue.open > 0)
        .map((queue) =>
            tr(t.confirm_queue, { count: queue.open, queue: queue.name, name: nameOf(queue.to) }),
        );
    if (repointRules.value > 0)
        out.push(one(t.confirm_rules_repoint, t.confirm_rules_repoint_one, repointRules.value));
    for (const rule of offRules.value) out.push(tr(t.confirm_rule_off, { name: rule.name }));
    if (repointPolicies.value > 0)
        out.push(one(t.confirm_sla, t.confirm_sla_one, repointPolicies.value));
    for (const policy of offPolicies.value) out.push(tr(t.confirm_sla_off, { name: policy.name }));
    if ((inv.value?.views.count ?? 0) > 0)
        out.push(tr(t.choice_views, { count: inv.value?.views.count ?? 0 }));
    return out;
});
const blocked = computed(() => {
    const why = inv.value?.blocked ?? null;
    if (why === null) return null;
    return why === 'queue_is_department_default'
        ? t.blocked_department_default
        : (t['blocked_' + why] ?? t.stopped_other);
});
const targetName = computed(
    () => props.targets.find((q) => q.id === targetQueueId.value)?.name ?? '',
);

function tr(template: string, replace: Record<string, string | number>): string {
    let out = template ?? '';
    for (const [key, value] of Object.entries(replace))
        out = out.replaceAll(':' + key, String(value));
    return out;
}
function focusHeading(): void {
    requestAnimationFrame(() => heading.value?.focus());
}
type Section = 'rules' | 'bots' | 'sla_policies' | 'views';
const ROW: Record<Section, string> = {
    rules: 'row_rules',
    bots: 'row_bots',
    sla_policies: 'row_sla',
    views: 'row_views',
};
function rowCount(section: Section): number {
    return section === 'views' ? (inv.value?.views.count ?? 0) : (inv.value?.[section].length ?? 0);
}
/** What stands behind a number. SEC-04: the view of somebody else is counted, never named. */
function rowNames(section: Section): string[] {
    if (section === 'views')
        return (inv.value?.views.items ?? []).map((view) => view.name ?? t.view_hidden);
    return (inv.value?.[section] ?? []).map((row) => row.name);
}
async function loadPreview(): Promise<void> {
    loadFailed.value = false;
    try {
        const response = await fetch(doorBase.value, {
            headers: { Accept: 'application/json' },
        });
        if (!response.ok) throw new Error(String(response.status));
        inv.value = (await response.json()) as Inventory;
    } catch {
        loadFailed.value = true;
    }
}
function goTo(next: number): void {
    step.value = next;
    postError.value = '';
    focusHeading();
}
async function execute(): Promise<void> {
    postError.value = '';
    staleTo.value = '';
    const answer = (choice: string | undefined): Record<string, unknown> =>
        choice === 'off'
            ? { new_target_queue_id: null, switch_off: true }
            : { new_target_queue_id: choice || targetQueueId.value || null };
    const choices: Record<string, unknown> = {
        rules: (inv.value?.rules ?? []).map((one) => ({
            id: one.id,
            ...answer(ruleChoice.value[one.id]),
        })),
        bots: (inv.value?.bots ?? []).map((one) => ({ id: one.id, ...answer(undefined) })),
        sla_policies: (inv.value?.sla_policies ?? []).map((one) => ({
            id: one.id,
            ...answer(slaChoice.value[one.id]),
        })),
        queue_targets: queueMoves.value
            .filter((queue) => queue.to !== '')
            .map((queue) => ({ queue_id: queue.id, target_queue_id: queue.to })),
    };
    if (targetQueueId.value !== '') choices.target_queue_id = targetQueueId.value;
    if (rgQueueId.value !== '') choices.replacement_rg_queue_id = rgQueueId.value;
    posting.value = true;
    const response = await fetch(doorBase.value, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-XSRF-TOKEN': decodeURIComponent(
                document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '',
            ),
        },
        body: JSON.stringify({ confirmation: typed.value, choices }),
    }).catch(() => null);
    posting.value = false;
    if (response?.status === 202) {
        goTo(4);
        poller = window.setInterval(() => void poll(), 1000);
        return;
    }
    const body = (await response?.json().catch(() => null)) as { refusal_code?: string } | null;
    if (body?.refusal_code === 'confirmation_stale') {
        await loadPreview();
        staleTo.value = inv.value?.confirmation ?? '';
        typed.value = '';
        return;
    }
    postError.value = t.not_started;
}
async function poll(): Promise<void> {
    try {
        const response = await fetch(
            `/org/restructure/${wizardName.value}/${props.target.id}/progress`,
            { headers: { Accept: 'application/json' } },
        );
        const body = (await response.json()) as Progress | { state: 'unknown' };
        if ('chunk' in body) progress.value = body;
        if (
            'state' in body &&
            body.state !== 'queued' &&
            body.state !== 'running' &&
            poller !== null
        ) {
            window.clearInterval(poller);
            poller = null;
        }
    } catch {
        /* keep polling */
    }
}
onMounted(() => void loadPreview());
onUnmounted(() => {
    if (poller !== null) window.clearInterval(poller);
});
</script>

<template>
    <main
        class="og-wz min-h-screen px-4 py-8"
        :style="{
            background: 'var(--ds-page-bg)',
            color: 'var(--ds-text-primary)',
        }"
    >
        <StopButton strip />
        <!-- J16: the 760px step card (max-w keeps 375 executable — the v3 deviation, cited) -->
        <div
            class="mx-auto w-full max-w-[760px] overflow-hidden rounded-[10px] border shadow-lg"
            :style="{
                background: 'var(--ds-panel-bg)',
                borderColor: 'var(--ds-border)',
            }"
        >
            <div
                class="border-b px-[18px] py-3.5"
                :style="{ borderColor: 'var(--ds-border-soft)' }"
            >
                <h1
                    ref="heading"
                    tabindex="-1"
                    aria-describedby="wizard-step-line"
                    class="m-0 text-[15px] font-semibold outline-none"
                    data-testid="wizard-title"
                >
                    {{
                        tr(kind === 'queue' ? t.title_queue : t.title_department, {
                            name: target.name,
                        })
                    }}
                </h1>
                <p
                    id="wizard-step-line"
                    class="mt-0.5 text-[11.5px]"
                    :style="{ color: 'var(--ds-text-secondary)' }"
                    data-testid="wizard-step-line"
                >
                    {{ tr(t.step_of, { n: step }) }} · {{ t['step' + step + '_label'] }}
                </p>
                <div class="mt-2.5 flex gap-1.5" aria-hidden="true">
                    <span
                        v-for="n in 4"
                        :key="n"
                        class="h-1 flex-1 rounded-full"
                        :style="{
                            background: n <= step ? 'var(--ds-accent)' : 'var(--ds-border)',
                        }"
                    ></span>
                </div>
            </div>

            <div class="flex flex-col gap-3 px-[18px] py-3.5">
                <!-- J19/J20: the checks are on their way -->
                <div v-if="inv === null && !loadFailed" role="status" data-testid="wizard-checking">
                    <p class="mb-3 text-[12px]" :style="{ color: 'var(--ds-text-secondary)' }">
                        {{ t.checking }}
                    </p>
                    <span v-for="n in 5" :key="n" class="og-sk mb-3 h-4" aria-hidden="true"></span>
                </div>

                <!-- load failure of the WHOLE preview -->
                <div
                    v-if="loadFailed"
                    class="rounded-lg border p-3"
                    :style="{
                        background: 'var(--ds-danger-bg)',
                        borderColor: 'var(--ds-danger-border)',
                    }"
                    data-testid="wizard-load-failed"
                >
                    <p
                        class="text-[12px] font-semibold"
                        :style="{ color: 'var(--ds-danger-strong)' }"
                    >
                        {{ t.load_failed }}
                    </p>
                    <button
                        type="button"
                        class="mt-2 rounded-md border px-2.5 py-1.5 text-[11px] font-semibold"
                        :style="{
                            borderColor: 'var(--ds-danger-border)',
                            color: 'var(--ds-danger-strong)',
                        }"
                        @click="void loadPreview()"
                    >
                        {{ t.retry }}
                    </button>
                </div>

                <!-- blocked: a department's default queue (EC-10), or rules this person may not change (SEC-04) -->
                <div
                    v-if="blocked !== null"
                    class="rounded-lg border p-3 text-[12px] leading-relaxed"
                    :style="{
                        background: 'var(--ds-danger-bg)',
                        borderColor: 'var(--ds-danger-border)',
                        color: 'var(--ds-danger-strong)',
                    }"
                    data-testid="wizard-blocked"
                >
                    {{ blocked }}
                </div>

                <!-- STEP 1 (J19): the inventory, one row per system, failures inline -->
                <template v-if="step === 1 && inv && !inv.blocked">
                    <p
                        class="text-[12.5px] leading-relaxed"
                        :style="{ color: 'var(--ds-text-secondary)' }"
                    >
                        {{ t.step1_intro }}
                    </p>
                    <div
                        class="overflow-hidden rounded-lg border"
                        :style="{ borderColor: 'var(--ds-border)' }"
                    >
                        <div
                            class="flex items-center gap-2.5 border-b px-3 py-2.5"
                            :style="{ borderColor: 'var(--ds-border-soft)' }"
                            data-testid="inv-row-tickets"
                        >
                            <span
                                class="w-14 flex-none text-right font-mono text-[15px] font-semibold tabular-nums"
                                >{{ inv.tickets.open }}</span
                            >
                            <span class="min-w-0 flex-1 text-[12.5px]">{{ t.row_tickets }}</span>
                            <span
                                v-if="inv.tickets.open > 0"
                                class="flex-none rounded-full px-2 py-px text-[10.5px] font-semibold"
                                :style="{
                                    background: 'var(--ds-danger-bg)',
                                    color: 'var(--ds-danger-strong)',
                                }"
                                >{{ t.badge_move }}</span
                            >
                            <a
                                v-if="kind === 'queue' && inv.tickets.open > 0"
                                :href="`/inbox?view=queue:${target.id}`"
                                class="flex-none text-[11.5px] underline"
                                >{{ t.view_link }}</a
                            >
                        </div>
                        <template
                            v-for="section in ['rules', 'bots', 'sla_policies', 'views'] as const"
                            :key="section"
                        >
                            <div
                                v-if="inv.checks[section]?.ok !== false"
                                class="flex flex-wrap items-center gap-x-2.5 border-b px-3 py-2.5 last:border-b-0"
                                :style="{ borderColor: 'var(--ds-border-soft)' }"
                                :data-testid="'inv-row-' + section"
                            >
                                <span
                                    class="w-14 flex-none text-right font-mono text-[15px] font-semibold tabular-nums"
                                    >{{ rowCount(section) }}</span
                                >
                                <span class="min-w-0 flex-1 text-[12.5px]">{{
                                    t[ROW[section]]
                                }}</span>
                                <span
                                    v-if="rowCount(section) > 0"
                                    class="flex-none rounded-full px-2 py-px text-[10.5px] font-semibold"
                                    :style="{
                                        background: 'var(--ds-warn-bg)',
                                        color: 'var(--ds-warn-text)',
                                    }"
                                    >{{
                                        section === 'views' ? t.badge_empty : t.badge_breaks
                                    }}</span
                                >
                                <button
                                    v-if="rowCount(section) > 0"
                                    type="button"
                                    class="flex-none text-[11.5px] underline"
                                    :aria-expanded="shown === section"
                                    :data-testid="'inv-see-' + section"
                                    @click="shown = shown === section ? null : section"
                                >
                                    {{ t.see }}
                                </button>
                                <ul
                                    v-if="shown === section"
                                    class="m-0 w-full list-none py-1 ps-[66px] text-[12px]"
                                    :style="{ color: 'var(--ds-text-secondary)' }"
                                >
                                    <li v-for="(name, n) in rowNames(section)" :key="n">
                                        {{ name }}
                                    </li>
                                </ul>
                            </div>
                            <!-- J19: the failed check row — red, reasoned, retryable -->
                            <div
                                v-else
                                class="flex items-center gap-2.5 border-b px-3 py-2.5 last:border-b-0"
                                :style="{
                                    background: 'var(--ds-danger-bg)',
                                    borderColor: 'var(--ds-danger-border)',
                                }"
                                :data-testid="'inv-failed-' + section"
                            >
                                <span class="min-w-0 flex-1">
                                    <span
                                        class="block text-[12px] font-semibold"
                                        :style="{ color: 'var(--ds-danger-strong)' }"
                                        >{{
                                            tr(t.check_failed, {
                                                system: t[ROW[section]],
                                            })
                                        }}</span
                                    >
                                    <span
                                        class="mt-px block text-[11px]"
                                        :style="{ color: 'var(--ds-danger-strong)' }"
                                        >{{ t.check_failed_body }}</span
                                    >
                                </span>
                                <button
                                    type="button"
                                    class="flex-none rounded-md border px-2.5 py-1.5 text-[11px] font-semibold"
                                    :style="{
                                        background: 'var(--ds-panel-bg)',
                                        borderColor: 'var(--ds-danger-border)',
                                        color: 'var(--ds-danger-strong)',
                                    }"
                                    :data-testid="'inv-retry-' + section"
                                    @click="void loadPreview()"
                                >
                                    {{ t.retry }}
                                </button>
                            </div>
                        </template>
                    </div>
                    <!-- J19: the incomplete banner + the deliberate partial-continue -->
                    <div
                        v-if="failedChecks.length > 0"
                        class="rounded-lg border p-3 text-[11.5px] leading-relaxed"
                        :style="{
                            background: 'var(--ds-danger-bg)',
                            borderColor: 'var(--ds-danger-border)',
                            color: 'var(--ds-danger-strong)',
                        }"
                        data-testid="wizard-incomplete"
                    >
                        <strong class="font-semibold">{{ t.incomplete_title }}</strong>
                        {{ t.incomplete_body }}
                        <label class="mt-2 flex items-center gap-2 text-[11.5px] font-semibold">
                            <input
                                v-model="partialAccepted"
                                type="checkbox"
                                data-testid="wizard-partial-accept"
                            />
                            {{ t.continue_partial }}
                        </label>
                    </div>
                    <div class="flex items-center gap-2">
                        <a
                            :href="back"
                            class="rounded-md border px-3 py-2 text-[12px] font-semibold no-underline"
                            :style="{
                                borderColor: 'var(--ds-border-strong)',
                                color: 'var(--ds-text-primary)',
                            }"
                            >{{ t.cancel }}</a
                        >
                        <button
                            type="button"
                            class="ml-auto rounded-md px-3.5 py-2 text-[12.5px] font-semibold disabled:opacity-50"
                            :style="{
                                background: 'var(--ds-accent)',
                                color: 'var(--ds-accent-contrast)',
                            }"
                            :disabled="failedChecks.length > 0 && !partialAccepted"
                            data-testid="wizard-next-1"
                            @click="goTo(2)"
                        >
                            {{ t.next }}
                        </button>
                    </div>
                </template>

                <!-- STEP 2: a choice for each reference (J16 step 2; J18's RG lock) -->
                <template v-if="step === 2 && inv">
                    <div
                        class="rounded-lg border p-3"
                        :style="{ borderColor: 'var(--ds-border)' }"
                        data-testid="choice-tickets"
                    >
                        <div class="flex items-center gap-2">
                            <span class="text-[12.5px] font-semibold">{{
                                tr(t.choice_tickets, { count: inv.tickets.open })
                            }}</span>
                            <span
                                v-if="needsTarget"
                                class="ml-auto text-[11px]"
                                :style="{ color: 'var(--ds-text-secondary)' }"
                                >{{ t.required }}</span
                            >
                        </div>
                        <div v-if="needsTarget" class="mt-2 flex items-center gap-2">
                            <label
                                class="whitespace-nowrap text-[12px]"
                                for="wizard-target"
                                :style="{ color: 'var(--ds-text-secondary)' }"
                                >{{ t.move_to }}</label
                            >
                            <select
                                id="wizard-target"
                                v-model="targetQueueId"
                                class="min-w-0 flex-1 rounded-[7px] border px-2.5 py-2 text-[12.5px]"
                                :style="{
                                    borderColor: 'var(--ds-accent)',
                                    background: 'var(--ds-panel-bg)',
                                    color: 'var(--ds-text-primary)',
                                }"
                                data-testid="wizard-target-select"
                            >
                                <option value="" disabled>{{ t.choose }}</option>
                                <option v-for="q in targets" :key="q.id" :value="q.id">
                                    {{ q.name }} · {{ q.department }}
                                </option>
                            </select>
                        </div>
                        <p
                            class="mt-1.5 text-[11.5px] leading-relaxed"
                            :style="{ color: 'var(--ds-text-secondary)' }"
                        >
                            {{ t.keep_note }}
                        </p>
                    </div>
                    <!-- J18: a queue of the department can send its tickets somewhere of its own -->
                    <div
                        v-if="needsTarget && queueMoves.length > 1"
                        class="rounded-lg border p-3"
                        :style="{ borderColor: 'var(--ds-border)' }"
                        data-testid="choice-queues"
                    >
                        <span class="text-[12.5px] font-semibold">{{ t.choice_queues }}</span>
                        <div
                            v-for="queue in queueMoves"
                            :key="queue.id"
                            class="mt-1.5 flex flex-wrap items-center gap-2 rounded-[7px] px-2.5 py-2"
                            :style="{ background: 'var(--ds-inset-bg)' }"
                        >
                            <span class="min-w-[140px] flex-1 text-[12px]">{{
                                tr(t.queue_holds, { name: queue.name, count: queue.open })
                            }}</span>
                            <select
                                v-model="queueChoice[queue.id]"
                                class="min-w-0 max-w-full rounded-md border px-2 py-1 text-[11px]"
                                :style="selectStyle"
                                :aria-label="tr(t.move_queue, { name: queue.name })"
                                :data-testid="'queue-to-' + queue.id"
                            >
                                <option :value="undefined">{{ t.same_queue }}</option>
                                <option v-for="q in targets" :key="q.id" :value="q.id">
                                    {{ q.name }} · {{ q.department }}
                                </option>
                            </select>
                        </div>
                    </div>
                    <!-- a choice for each rule and each SLA policy; the tickets' queue is what an untouched one means -->
                    <div
                        v-for="group in [
                            {
                                key: 'rules',
                                rows: inv.rules,
                                title: t.choice_rules,
                                at: ruleChoice,
                            },
                            {
                                key: 'sla_policies',
                                rows: inv.sla_policies,
                                title: t.choice_sla,
                                at: slaChoice,
                            },
                        ].filter((one) => one.rows.length > 0)"
                        :key="group.key"
                        class="rounded-lg border p-3"
                        :style="{ borderColor: 'var(--ds-border)' }"
                        :data-testid="'choice-' + group.key"
                    >
                        <span class="text-[12.5px] font-semibold">{{
                            tr(group.title, { count: group.rows.length })
                        }}</span>
                        <div
                            v-for="row in group.rows"
                            :key="row.id"
                            class="mt-1.5 flex flex-wrap items-center gap-2 rounded-[7px] px-2.5 py-2"
                            :style="{ background: 'var(--ds-inset-bg)' }"
                        >
                            <span class="min-w-[140px] flex-1 text-[12px]">{{ row.name }}</span>
                            <select
                                v-model="group.at[row.id]"
                                class="min-w-0 max-w-full rounded-md border px-2 py-1 text-[11px]"
                                :style="selectStyle"
                                :aria-label="row.name"
                                :data-choice="row.id"
                            >
                                <option :value="undefined">
                                    {{
                                        targetQueueId === ''
                                            ? t.choose
                                            : tr(t.repoint, { name: targetName })
                                    }}
                                </option>
                                <template v-for="q in targets" :key="q.id">
                                    <option v-if="q.id !== targetQueueId" :value="q.id">
                                        {{ tr(t.repoint, { name: q.name }) }}
                                    </option>
                                </template>
                                <option value="off">{{ t.switch_off }}</option>
                            </select>
                        </div>
                    </div>
                    <p
                        v-if="inv.views.count > 0"
                        class="m-0 text-[11.5px]"
                        :style="{ color: 'var(--ds-text-secondary)' }"
                    >
                        {{ tr(t.choice_views, { count: inv.views.count }) }}
                    </p>
                    <!-- J18: the RG lock — a red card, a required choice, a reasoned disabled Next -->
                    <div
                        v-if="rgRequired"
                        class="rounded-[7px] border p-3"
                        :style="{
                            background: 'var(--ds-danger-bg)',
                            borderColor: 'var(--ds-danger-border)',
                        }"
                        data-testid="wizard-rg-card"
                    >
                        <p
                            class="text-[12px] font-semibold"
                            :style="{ color: 'var(--ds-danger-strong)' }"
                        >
                            🔒 {{ t.rg_title }}
                        </p>
                        <p
                            class="mt-1 text-[11.5px] leading-relaxed"
                            :style="{ color: 'var(--ds-danger-strong)' }"
                        >
                            {{ t.rg_body }}
                        </p>
                        <div class="mt-2 flex items-center gap-2">
                            <label
                                class="whitespace-nowrap text-[11.5px]"
                                for="wizard-rg"
                                :style="{ color: 'var(--ds-danger-strong)' }"
                                >{{ t.rg_label }}</label
                            >
                            <select
                                id="wizard-rg"
                                v-model="rgQueueId"
                                class="min-w-0 flex-1 rounded-md border px-2.5 py-1.5 text-[12px]"
                                :style="{
                                    background: 'var(--ds-panel-bg)',
                                    borderColor: 'var(--ds-danger-border)',
                                    color: 'var(--ds-text-primary)',
                                }"
                                data-testid="wizard-rg-select"
                            >
                                <option value="" disabled>{{ t.choose }}</option>
                                <option v-for="q in targets" :key="q.id" :value="q.id">
                                    {{ q.name }} · {{ q.department }}
                                </option>
                            </select>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            class="rounded-md border px-3 py-2 text-[12px] font-semibold"
                            :style="{
                                borderColor: 'var(--ds-border-strong)',
                                color: 'var(--ds-text-primary)',
                            }"
                            @click="goTo(1)"
                        >
                            {{ t.back }}
                        </button>
                        <span
                            v-if="rgRequired && rgQueueId === ''"
                            class="text-[11.5px]"
                            :style="{ color: 'var(--ds-warn-text)' }"
                            data-testid="wizard-rg-blocked"
                            >{{ t.rg_blocked }}</span
                        >
                        <button
                            type="button"
                            class="ml-auto rounded-md px-3.5 py-2 text-[12.5px] font-semibold disabled:opacity-50"
                            :style="{
                                background: 'var(--ds-accent)',
                                color: 'var(--ds-accent-contrast)',
                            }"
                            :disabled="!step2Ready"
                            data-testid="wizard-next-2"
                            @click="goTo(3)"
                        >
                            {{ t.next }}
                        </button>
                    </div>
                </template>

                <!-- STEP 3 (J16): what happens + the typed confirmation (AC-07: the server's phrase) -->
                <template v-if="step === 3 && inv">
                    <p class="text-[12.5px] font-semibold">{{ t.confirm_header }}</p>
                    <div class="flex flex-col gap-1.5" data-testid="wizard-confirm-list">
                        <p
                            v-if="inv.tickets.open > 0"
                            class="m-0 flex gap-2 text-[12.5px] leading-relaxed"
                            :style="{ color: 'var(--ds-text-secondary)' }"
                        >
                            <span aria-hidden="true">→</span>
                            <span>{{
                                tr(t.confirm_tickets, { count: inv.tickets.open, name: targetName })
                            }}</span>
                        </p>
                        <p
                            v-for="line in happens"
                            :key="line"
                            class="m-0 flex gap-2 text-[12.5px] leading-relaxed"
                            :style="{ color: 'var(--ds-text-secondary)' }"
                        >
                            <span aria-hidden="true">→</span>
                            <span>{{ line }}</span>
                        </p>
                        <p
                            class="m-0 flex gap-2 text-[12.5px] leading-relaxed"
                            :style="{ color: 'var(--ds-text-secondary)' }"
                        >
                            <span aria-hidden="true">→</span>
                            <span>{{
                                kind === 'queue'
                                    ? t.confirm_deleted_queue
                                    : t.confirm_deleted_department
                            }}</span>
                        </p>
                    </div>
                    <div>
                        <label
                            class="block text-[11.5px] font-semibold"
                            for="wizard-typed"
                            :style="{ color: 'var(--ds-text-secondary)' }"
                        >
                            {{ tr(t.type_label, { phrase: inv.confirmation }) }}
                        </label>
                        <input
                            id="wizard-typed"
                            v-model="typed"
                            type="text"
                            class="mt-1 w-full rounded-[7px] border px-2.5 py-2 font-mono text-[12.5px]"
                            :style="{
                                borderColor: 'var(--ds-border-strong)',
                                background: 'var(--ds-panel-bg)',
                                color: 'var(--ds-text-primary)',
                            }"
                            data-testid="wizard-typed"
                        />
                        <p
                            v-if="typed !== '' && typed !== inv.confirmation"
                            class="mt-1 text-[11.5px]"
                            :style="{ color: 'var(--ds-danger-strong)' }"
                            data-testid="wizard-typed-mismatch"
                        >
                            {{ tr(t.type_mismatch, { phrase: inv.confirmation }) }}
                        </p>
                        <p
                            v-if="staleTo !== ''"
                            class="mt-1 text-[11.5px]"
                            :style="{ color: 'var(--ds-warn-text)' }"
                            data-testid="wizard-stale"
                        >
                            {{ tr(t.stale, { phrase: staleTo }) }}
                        </p>
                        <p
                            v-if="postError !== ''"
                            class="mt-1 text-[11.5px]"
                            :style="{ color: 'var(--ds-danger-strong)' }"
                            data-testid="wizard-post-error"
                        >
                            {{ postError }}
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            class="rounded-md border px-3 py-2 text-[12px] font-semibold"
                            :style="{
                                borderColor: 'var(--ds-border-strong)',
                                color: 'var(--ds-text-primary)',
                            }"
                            @click="goTo(2)"
                        >
                            {{ t.back }}
                        </button>
                        <button
                            type="button"
                            class="ml-auto rounded-md px-3.5 py-2 text-[12.5px] font-semibold disabled:opacity-50"
                            :style="{
                                background: 'var(--ds-danger-strong)',
                                color: 'var(--ds-accent-contrast)',
                            }"
                            :disabled="typed !== inv.confirmation || posting"
                            data-testid="wizard-execute"
                            @click="void execute()"
                        >
                            {{ kind === 'queue' ? t.execute_queue : t.execute }}
                        </button>
                    </div>
                </template>

                <!-- STEP 4 (J16): progress from the mover's own row; a polite live region -->
                <template v-if="step === 4">
                    <div
                        class="flex flex-col gap-2"
                        aria-live="polite"
                        data-testid="wizard-progress"
                    >
                        <!-- The references change before the first ticket moves, so nothing new arrives meanwhile. -->
                        <div
                            v-for="row in stepsBefore"
                            :key="row"
                            class="flex items-center gap-2.5 text-[12.5px]"
                        >
                            <span
                                class="flex-none rounded-full px-2 py-px text-[10.5px] font-semibold"
                                :style="{
                                    background: 'var(--ds-success-bg)',
                                    color: 'var(--ds-success-text)',
                                }"
                                >{{ t.chip_done }}</span
                            >
                            {{ row }}
                        </div>
                        <div class="flex flex-wrap items-center gap-2.5">
                            <span
                                class="flex-none rounded-full px-2 py-px text-[10.5px] font-semibold"
                                :style="
                                    progress?.state === 'done'
                                        ? {
                                              background: 'var(--ds-success-bg)',
                                              color: 'var(--ds-success-text)',
                                          }
                                        : {
                                              background: 'var(--ds-inset-bg)',
                                              border: '1px solid var(--ds-border)',
                                              color: 'var(--ds-text-secondary)',
                                          }
                                "
                                data-testid="wizard-progress-chip"
                                >{{
                                    progress?.state === 'done'
                                        ? t.chip_done
                                        : progress?.state.startsWith('stopped_')
                                          ? t.chip_stopped
                                          : progress?.state === 'running'
                                            ? t.chip_moving
                                            : t.chip_waiting
                                }}</span
                            >
                            <span class="min-w-0 flex-1 text-[12.5px]">{{
                                targetName === ''
                                    ? t.progress_empty
                                    : tr(t.progress_tickets, { name: targetName })
                            }}</span>
                            <span
                                class="flex-none font-mono text-[11px]"
                                :style="{ color: 'var(--ds-text-secondary)' }"
                                >{{
                                    tr(t.chunks, {
                                        moved: progress?.moved ?? 0,
                                        total: inv?.tickets.total ?? 0,
                                    })
                                }}</span
                            >
                        </div>
                        <p
                            v-if="progress?.state === 'running' && progress.chunk_total > 1"
                            class="m-0 text-[11.5px]"
                            :style="{ color: 'var(--ds-text-secondary)' }"
                        >
                            {{ tr(t.batch, { n: progress.chunk, of: progress.chunk_total }) }}
                        </p>
                        <p
                            v-if="progress?.state.startsWith('stopped_')"
                            class="m-0 rounded-lg border p-2.5 text-[11.5px] leading-relaxed"
                            :style="{
                                background: 'var(--ds-danger-bg)',
                                borderColor: 'var(--ds-danger-border)',
                                color: 'var(--ds-danger-strong)',
                            }"
                            data-testid="wizard-stopped"
                        >
                            {{
                                progress.state === 'stopped_operator_gone'
                                    ? t.stopped_operator_gone
                                    : progress.state === 'stopped_permission_lost'
                                      ? t.stopped_permission_lost
                                      : t.stopped_other
                            }}
                        </p>
                    </div>
                    <div
                        class="flex items-center gap-2.5 border-t pt-3"
                        :style="{ borderColor: 'var(--ds-border-soft)' }"
                    >
                        <span class="text-[11.5px]" :style="{ color: 'var(--ds-text-muted)' }">{{
                            t.close_note
                        }}</span>
                        <a
                            :href="back"
                            class="ml-auto rounded-[7px] border px-3.5 py-2 text-[12.5px] font-semibold no-underline"
                            :style="{
                                background: 'var(--ds-accent)',
                                borderColor: 'var(--ds-accent)',
                                color: 'var(--ds-accent-contrast)',
                            }"
                            data-testid="wizard-close"
                            >{{ t.close }}</a
                        >
                    </div>
                </template>
            </div>
        </div>
    </main>
</template>
