<script setup lang="ts">
// Doc 17 FR-15, FR-16, EC-05: one erasure from the request to the report. Whoever asked cannot
// approve; the server refuses it too.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AuditDialog from '../../../Components/Audit/AuditDialog.vue';
import AuditShell from '../../../Components/Audit/AuditShell.vue';
import AuditTime from '../../../Components/Audit/AuditTime.vue';
import CopyId from '../../../Components/Audit/CopyId.vue';
import { copy, door, fieldErrors, number, type Copy } from '../../../Components/Audit/audit';
import { absolute, day } from '../../../Components/Audit/auditTime';
import { privacyTabs } from '../../../Components/Audit/tabs';
import StatusChip from '../../../Components/Privacy/StatusChip.vue';

type Kept = { key: string; kind: string; count: number | null; text: string };
type Hold = {
    id: string;
    whole: boolean;
    object: string | null;
    reason: string | null;
    conversations: number;
};
type Review = {
    /** what the approver has before them; the server refuses an approval of anything else */
    digest?: string;
    /** null = the service that knows it does not answer now */
    counts: Record<string, number | null>;
    kept: Kept[];
    open_tickets?: { id: string; number: number }[];
    holds?: Hold[];
    undecided?: number;
    needs_merged_scope?: boolean;
    can_choose_merged?: boolean;
    family?: number;
    profiles: number;
    conversations: number;
};
type Report = {
    classes: { class: string; before: number; after: number }[];
    kept: Kept[];
    entries: { id: string; action: string; at: string; stage: string | null; seal?: string }[];
    backups_expired_by: string;
    backup_days: number;
};
type Request = {
    id: string;
    reference: string;
    customer: { id: string; name: string | null; code: string; erased: boolean };
    source: string;
    scope: string;
    merged_scope: string | null;
    status: string;
    requested_by: string;
    requested_at: string;
    mine: boolean;
    decided_by: string | null;
    decided_at: string | null;
    notes: string;
    decision_note: string | null;
    hold_decision: { decision: string; note: string; by_label: string; at: string } | null;
    stages: {
        stage: string;
        status: string;
        before: number | null;
        erased: number;
        reference: string | null;
    }[];
    backups: { days: number; by: string };
    review?: Review;
    report?: Report;
    /** conversations that an earlier hold kept, and how many of them are still held */
    rest?: { conversations: number; held: number } | null;
};
const props = defineProps<{
    t: Copy;
    can: Record<string, boolean>;
    id: string;
    reference: string;
    timezone: string;
    language: string;
    actions: Record<string, string>;
}>();
const p = copy(props.t, 'erasure');
const c = copy(props.t, 'common');
const word = copy(props.t);
const url = '/admin/privacy/erasures/' + props.id;

const request = ref<Request | null>(null);
const failed = ref(false);
const notice = ref('');
const error = ref('');
const busy = ref(false);
let timer = 0;

async function load(): Promise<void> {
    window.clearTimeout(timer);
    const answer = await door('GET', url + '/state');
    failed.value = !answer.ok;
    if (!answer.ok) return;
    request.value = answer.json as unknown as Request;
    if (['approved', 'running'].includes(request.value.status))
        timer = window.setTimeout(load, 2000);
}
onMounted(load);
onBeforeUnmount(() => window.clearTimeout(timer));

const review = computed(() => request.value?.review);
const holds = computed(() => review.value?.holds ?? []);
const whole = computed(() => holds.value.some((h) => h.whole));
const part = computed(() => holds.value.filter((h) => !h.whole));
const heldConversations = computed(() => part.value.reduce((n, h) => n + h.conversations, 0));
const waiting = computed(() => request.value?.status === 'requested');
const holdStop = computed(
    () =>
        request.value?.status === 'failed' &&
        request.value.stages.some((s) => s.reference === 'HOLD'),
);
const ticketStop = computed(
    () =>
        request.value?.status === 'failed' &&
        request.value.stages.some((s) => s.reference === 'TICKET'),
);
const deciding = computed(() => waiting.value || holdStop.value || ticketStop.value);
const blocked = computed(
    () =>
        whole.value ||
        (review.value?.open_tickets?.length ?? 0) > 0 ||
        (review.value?.undecided ?? 0) > 0 ||
        review.value?.needs_merged_scope === true,
);
const goes = computed(() =>
    Object.entries(review.value?.counts ?? {}).flatMap(([key, count]) =>
        count ? [[key, count] as const] : [],
    ),
);
const kinds = (wanted: number | null): string =>
    Object.entries(review.value?.counts ?? {})
        .filter(([, count]) => count === wanted)
        .map(([key]) => word('class.' + key))
        .join(', ');
const zero = computed(() => kinds(0));
const unknown = computed(() => kinds(null));
const step = computed(() =>
    request.value === null || waiting.value
        ? blocked.value
            ? 0
            : 1
        : request.value.report
          ? 3
          : 2,
);
const ended = computed(() => ['rejected', 'canceled'].includes(request.value?.status ?? ''));
const done = computed(() => request.value?.stages.filter((s) => s.status === 'done').length ?? 0);
const stopped = computed(() => request.value?.stages.find((s) => s.status === 'failed'));

/** Every step on this page is one call that is answered, or refused with a reason in words. */
async function act(path: string, body: unknown): Promise<boolean> {
    busy.value = true;
    const answer = await door('POST', url + path, body);
    busy.value = false;
    error.value = answer.ok
        ? ''
        : (Object.values(fieldErrors(answer))[0] ??
          (typeof answer.json.detail === 'string' && answer.status < 500
              ? answer.json.detail
              : c('offline')));
    if (answer.ok) await load();
    return answer.ok;
}

const holdChoice = ref('');
const holdNote = ref('');
async function decideHold(): Promise<void> {
    if (await act('/review', { hold_decision: holdChoice.value, hold_note: holdNote.value }))
        notice.value = p('saved');
}
const editing = ref<string | null>(null);
const text = ref('');
async function saveReason(): Promise<void> {
    if (editing.value && (await act('/review', { retained: { [editing.value]: text.value } }))) {
        editing.value = null;
        notice.value = p('saved');
    }
}

const dialog = ref<'approve' | 'reject' | 'cancel' | null>(null);
const typed = ref('');
const why = ref('');
function ask(which: 'approve' | 'reject' | 'cancel'): void {
    typed.value = why.value = error.value = '';
    dialog.value = which;
}
async function confirm(): Promise<void> {
    const body =
        dialog.value === 'approve'
            ? {
                  reference: typed.value.trim(),
                  note: why.value || null,
                  review: review.value?.digest ?? '',
              }
            : { reason: why.value };
    if (await act('/' + dialog.value, body)) dialog.value = null;
    else if (dialog.value === 'approve') await load(); // it may have been refused because the review changed
}

const restNotes = ref('');
async function askForRest(): Promise<void> {
    if (request.value === null) return;
    busy.value = true;
    const answer = await door('POST', '/admin/privacy/erasures', {
        customer_id: request.value.customer.id,
        source: request.value.source,
        scope: 'full',
        notes: restNotes.value,
    });
    busy.value = false;
    if (answer.ok) window.location.href = '/admin/privacy/erasures/' + String(answer.json.id);
    else error.value = Object.values(fieldErrors(answer))[0] ?? String(answer.json.detail ?? '');
}
const annex = ref(props.language !== 'en');
const report = (format: string): string => `${url}/report?format=${format}&annex=${+annex.value}`;
</script>

<template>
    <AuditShell
        :t="t"
        section="privacy"
        :tabs="privacyTabs(t, can)"
        active="erasures"
        :title="p('title', { reference })"
        :sub="p('sub')"
    >
        <template #actions
            ><a class="bo-btn sm" href="/admin/privacy/erasures">{{ c('back') }}</a></template
        >
        <div v-if="failed" class="au-card bo-empty" role="alert">
            <b>{{ c('error') }}</b>
            <button type="button" class="bo-btn" @click="load">{{ c('retry') }}</button>
        </div>
        <p v-if="request === null && !failed" role="status" class="au-card au-pad">
            {{ c('loading') }}
        </p>
        <template v-if="request">
            <p v-if="notice" role="status" class="bo-readnote au-flat">{{ notice }}</p>
            <p v-if="error && dialog === null" role="alert" class="au-error">{{ error }}</p>

            <section class="au-card au-pad au-form" data-testid="erasure-head">
                <div class="au-row">
                    <h4 class="au-title">{{ request.customer.name ?? c('unknown') }}</h4>
                    <span class="au-muted">{{ request.customer.code }}</span>
                    <StatusChip :status="request.status" :t="t" data-testid="erasure-status" />
                    <a :href="'/customers/' + request.customer.id">{{ p('profile_link') }}</a>
                </div>
                <dl class="au-facts">
                    <dt>{{ word('erasures.source') }}</dt>
                    <dd>{{ word('source.' + request.source) }}</dd>
                    <dt>{{ word('erasures.scope') }}</dt>
                    <dd>{{ word('scope.' + request.scope) }}</dd>
                    <dt>{{ word('erasures.asked') }}</dt>
                    <dd>
                        {{
                            p('asked_by', {
                                name: request.requested_by,
                                time: absolute(request.requested_at, timezone),
                            })
                        }}
                    </dd>
                    <dt>{{ p('notes') }}</dt>
                    <dd class="au-reason">{{ request.notes }}</dd>
                    <template v-if="request.decided_by && request.decided_at">
                        <dt>{{ p('step_decide') }}</dt>
                        <dd>
                            {{
                                p('decided_by', {
                                    name: request.decided_by,
                                    time: absolute(request.decided_at, timezone),
                                })
                            }}
                        </dd>
                    </template>
                    <template v-if="request.decision_note">
                        <dt>{{ p('decision_note') }}</dt>
                        <dd class="au-reason">{{ request.decision_note }}</dd>
                    </template>
                </dl>
                <ol v-if="!ended" class="pv-path" :aria-label="p('steps')">
                    <li
                        v-for="(key, i) in ['review', 'decide', 'run', 'report']"
                        :key="key"
                        :class="{ past: i < step }"
                        :aria-current="i === step ? 'step' : undefined"
                    >
                        {{ p('step_' + key) }}
                    </li>
                </ol>
            </section>

            <section
                v-if="request.status === 'failed'"
                class="bo-warnbox au-flat au-form"
                role="alert"
                data-testid="erasure-stopped"
            >
                <b>{{ p('failed_title', { stage: word('stage.' + (stopped?.stage ?? '')) }) }}</b>
                <p>
                    {{
                        holdStop
                            ? p('failed_hold')
                            : ticketStop
                              ? p('failed_ticket')
                              : p('failed_body', { reference: stopped?.reference ?? '?' })
                    }}
                </p>
                <button
                    type="button"
                    class="bo-btn au-start"
                    :disabled="busy || (holdStop && ((review?.undecided ?? 0) > 0 || whole))"
                    data-testid="erasure-retry"
                    @click="act('/retry', {})"
                >
                    {{ p('retry') }}
                </button>
            </section>

            <section
                v-if="request.status !== 'requested' && !ended"
                class="au-card au-pad au-form"
                data-testid="erasure-progress"
            >
                <div class="au-row">
                    <h4 class="au-title">{{ p('progress') }}</h4>
                    <span class="au-muted" role="status">{{
                        p('progress_of', { done, all: request.stages.length })
                    }}</span>
                </div>
                <progress
                    :value="done"
                    :max="request.stages.length || 1"
                    :aria-label="p('progress')"
                ></progress>
                <p v-if="['approved', 'running'].includes(request.status)" class="au-muted">
                    {{ p('keep_open') }}
                </p>
                <ul class="pv-stages">
                    <li v-for="s in request.stages" :key="s.stage" :data-stage="s.status">
                        <span>{{ word('stage.' + s.stage) }}</span>
                        <span class="au-muted">{{
                            s.stage === 'verification'
                                ? ''
                                : s.erased > 0
                                  ? p('erased_count', { count: number(s.erased) })
                                  : s.before
                                    ? p('found_count', { count: number(s.before) })
                                    : ''
                        }}</span>
                        <StatusChip :status="s.status" :t="t" group="erasure.stage_state" />
                    </li>
                </ul>
            </section>

            <section v-if="request.rest" class="au-card au-pad au-form" data-testid="erasure-rest">
                <h4 class="au-title">{{ p('rest_title') }}</h4>
                <p v-if="request.rest.held > 0">
                    {{ p('rest_held', { count: number(request.rest.held) }) }}
                </p>
                <form v-else class="au-form" @submit.prevent="askForRest">
                    <p>{{ p('rest_free', { count: number(request.rest.conversations) }) }}</p>
                    <label class="au-field">
                        <span>{{ p('rest_notes') }}</span>
                        <textarea
                            v-model="restNotes"
                            rows="2"
                            required
                            minlength="5"
                            maxlength="2000"
                            data-testid="rest-notes"
                        ></textarea>
                    </label>
                    <button
                        type="submit"
                        class="bo-btn au-start"
                        :disabled="busy"
                        data-testid="rest-send"
                    >
                        {{ p('rest_send') }}
                    </button>
                </form>
            </section>

            <section
                v-if="request.report"
                class="au-card au-pad au-form"
                data-testid="erasure-report"
            >
                <div>
                    <h4 class="au-title">{{ p('report') }}</h4>
                    <p class="au-muted">{{ p('report_lead') }}</p>
                </div>
                <div class="au-row">
                    <a class="bo-btn p" :href="report('pdf')" data-testid="report-pdf">{{
                        p('pdf')
                    }}</a>
                    <a class="bo-btn" :href="report('html')">{{ p('html') }}</a>
                    <label v-if="language !== 'en'" class="au-check"
                        ><input v-model="annex" type="checkbox" />{{ p('annex') }}</label
                    >
                </div>
                <div class="au-scroll">
                    <table class="au-table">
                        <caption class="sr-only">
                            {{
                                p('goes_table')
                            }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ p('class') }}</th>
                                <th scope="col">{{ p('before') }}</th>
                                <th scope="col">{{ p('after') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="row in request.report.classes.filter((r) => r.before > 0)"
                                :key="row.class"
                            >
                                <th scope="row">{{ word('class.' + row.class) }}</th>
                                <td>{{ number(row.before) }}</td>
                                <td>{{ number(row.after) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p>{{ p('nothing_left') }}</p>
                <p>
                    {{
                        p('backups', {
                            day: day(request.report.backups_expired_by),
                            days: number(request.report.backup_days),
                        })
                    }}
                </p>
                <details>
                    <summary>{{ p('proof') }}</summary>
                    <p class="au-muted">
                        {{ p('proof_lead') }}
                        <a
                            v-if="can['audit.view']"
                            :href="`/admin/audit/log?object_type=erasure_request&object=${request.id}&from=${request.requested_at.slice(0, 10)}`"
                            >{{ p('entries_link') }}</a
                        >
                    </p>
                    <ul class="pv-stages">
                        <li v-for="entry in request.report.entries" :key="entry.id">
                            <span
                                >{{ actions[entry.action] ?? entry.action
                                }}{{ entry.stage ? ': ' + word('stage.' + entry.stage) : ''
                                }}<br /><span class="au-muted"
                                    ><AuditTime
                                        :at="entry.at"
                                        :timezone="timezone"
                                        :label="c('utc')" /></span
                            ></span>
                            <CopyId :value="entry.id" :t="t" />
                            <span class="bo-chip" :class="{ ok: entry.seal === 'sealed' }">{{
                                p('seal.' + (entry.seal ?? 'pending'))
                            }}</span>
                        </li>
                    </ul>
                </details>
            </section>

            <section
                v-if="deciding && review"
                class="au-card au-pad au-form"
                data-testid="erasure-blockers"
            >
                <h4 class="au-title">{{ p('blockers') }}</h4>
                <p
                    v-if="!blocked && holds.length === 0 && !review.can_choose_merged"
                    class="au-muted"
                >
                    {{ p('blockers_none') }}
                </p>

                <div v-if="review.open_tickets?.length" class="bo-warnbox au-flat">
                    {{ p('open_tickets') }}
                    <ul class="au-inline">
                        <li v-for="ticket in review.open_tickets" :key="ticket.id">
                            <a :href="'/inbox?ticket=' + ticket.id">{{
                                p('open_ticket', { number: ticket.number })
                            }}</a>
                        </li>
                    </ul>
                </div>

                <fieldset v-if="review.can_choose_merged && waiting" class="au-choices">
                    <legend class="au-legend">{{ p('merged_title') }}</legend>
                    <p class="au-muted">{{ p('merged_body') }}</p>
                    <label
                        v-for="key in ['record_only', 'whole_family']"
                        :key="key"
                        class="au-check"
                        ><input
                            type="radio"
                            name="merged"
                            :value="key"
                            :checked="request.merged_scope === key"
                            :disabled="busy"
                            :data-testid="'merged-' + key"
                            @change="act('/review', { merged_scope: key })"
                        /><span
                            >{{ p('merged_' + key) }}<br /><span class="au-muted">{{
                                p(`merged_${key}_hint`, { count: review.family ?? 1 })
                            }}</span></span
                        ></label
                    >
                </fieldset>
                <p v-else-if="review.profiles > 1" class="au-muted">
                    {{ p('family', { count: review.profiles }) }}
                </p>

                <div v-if="holds.length" class="bo-warnbox au-flat au-form" data-testid="hold-box">
                    <b>{{
                        whole
                            ? p('hold_whole')
                            : heldConversations === 1
                              ? p('hold_part_one')
                              : p('hold_part', { count: number(heldConversations) })
                    }}</b>
                    <p v-for="hold in holds" :key="hold.id">
                        {{
                            hold.reason ? p('hold_reason', { reason: hold.reason }) : p('hold_mark')
                        }}
                    </p>
                    <a v-if="can['audit.view']" href="/admin/audit/holds">{{ p('holds_link') }}</a>
                    <p v-if="request.hold_decision">
                        {{
                            p('hold_decided', {
                                name: request.hold_decision.by_label,
                                time: absolute(request.hold_decision.at, timezone),
                                decision: p('hold_decision.' + request.hold_decision.decision),
                            })
                        }}<br />{{ request.hold_decision.note }}
                    </p>
                    <form
                        v-if="!whole && (review.undecided ?? 0) > 0"
                        class="au-form"
                        data-testid="hold-decision"
                        @submit.prevent="decideHold"
                    >
                        <div class="au-choices" role="radiogroup" :aria-label="p('blockers')">
                            <label v-for="key in ['keep_held', 'wait']" :key="key" class="au-check"
                                ><input
                                    v-model="holdChoice"
                                    type="radio"
                                    name="hold"
                                    :value="key"
                                    required
                                    :data-testid="'hold-' + key"
                                />{{ p(key === 'wait' ? 'hold_wait' : 'hold_keep') }}</label
                            >
                        </div>
                        <label class="au-field">
                            <span>{{ p('hold_note') }}</span>
                            <textarea
                                v-model="holdNote"
                                rows="2"
                                required
                                minlength="10"
                                maxlength="2000"
                                data-testid="hold-note"
                            ></textarea>
                        </label>
                        <button
                            type="submit"
                            class="bo-btn au-start"
                            :disabled="busy"
                            data-testid="hold-save"
                        >
                            {{ p('hold_save') }}
                        </button>
                    </form>
                </div>
            </section>

            <div v-if="review && !request.report" class="pv-two">
                <section class="au-card au-pad au-form" data-testid="erasure-goes">
                    <h4 class="au-title">{{ p('goes') }}</h4>
                    <p v-if="goes.length === 0 && !unknown" class="au-muted">{{ p('nothing') }}</p>
                    <table v-else class="au-table pv-tight">
                        <caption class="sr-only">
                            {{
                                p('goes_table')
                            }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ p('class') }}</th>
                                <th scope="col">{{ p('count') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="[key, count] in goes" :key="key">
                                <th scope="row">{{ word('class.' + key) }}</th>
                                <td>{{ number(count) }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-if="unknown" class="bo-warnbox au-flat" data-testid="erasure-unknown">
                        {{ p('unknown', { list: unknown }) }}
                    </p>
                    <p v-if="zero" class="au-muted">{{ p('zero', { list: zero }) }}</p>
                    <p>
                        {{
                            p('backups', {
                                day: day(request.backups.by),
                                days: number(request.backups.days),
                            })
                        }}
                    </p>
                </section>
                <section class="au-card au-pad au-form" data-testid="erasure-stays">
                    <h4 class="au-title">{{ p('stays') }}</h4>
                    <ul class="pv-kept">
                        <li v-for="kept in review.kept" :key="kept.key">
                            <div class="au-row">
                                <b>{{ word(`kept.${kept.key}.title`) }}</b>
                                <span v-if="kept.count !== null">{{ number(kept.count) }}</span>
                                <span class="bo-chip">{{ p(kept.kind) }}</span>
                            </div>
                            <form
                                v-if="editing === kept.key"
                                class="au-under"
                                @submit.prevent="saveReason"
                            >
                                <label class="au-field">
                                    <span>{{
                                        p('reason_for', { what: word(`kept.${kept.key}.title`) })
                                    }}</span>
                                    <textarea
                                        v-model="text"
                                        rows="3"
                                        required
                                        minlength="5"
                                        maxlength="1000"
                                    ></textarea>
                                </label>
                                <div class="au-row">
                                    <button type="submit" class="bo-btn sm" :disabled="busy">
                                        {{ p('save') }}
                                    </button>
                                    <button type="button" class="bo-btn sm" @click="editing = null">
                                        {{ c('cancel') }}
                                    </button>
                                </div>
                            </form>
                            <p v-else>
                                {{ kept.text }}
                                <button
                                    v-if="waiting"
                                    type="button"
                                    class="bo-link"
                                    :aria-label="`${p('edit')}: ${word(`kept.${kept.key}.title`)}`"
                                    @click="((editing = kept.key), (text = kept.text))"
                                >
                                    {{ p('edit') }}
                                </button>
                            </p>
                        </li>
                    </ul>
                </section>
            </div>

            <section v-if="waiting" class="au-card au-pad au-form" data-testid="erasure-decide">
                <h4 class="au-title">{{ p('step_decide') }}</h4>
                <p>{{ request.mine ? p('waiting_other') : p('waiting_you') }}</p>
                <div class="au-row">
                    <button
                        v-if="!request.mine"
                        type="button"
                        class="bo-btn danger"
                        :disabled="blocked"
                        data-testid="erasure-approve"
                        @click="ask('approve')"
                    >
                        {{ p('approve') }}
                    </button>
                    <button
                        v-if="!request.mine"
                        type="button"
                        class="bo-btn"
                        data-testid="erasure-reject"
                        @click="ask('reject')"
                    >
                        {{ p('reject') }}
                    </button>
                    <button
                        v-if="request.mine"
                        type="button"
                        class="bo-btn"
                        data-testid="erasure-cancel"
                        @click="ask('cancel')"
                    >
                        {{ p('cancel') }}
                    </button>
                    <span v-if="!request.mine && blocked" class="au-muted">{{
                        p('blockers')
                    }}</span>
                </div>
            </section>
        </template>

        <AuditDialog
            v-if="dialog"
            :title="p(dialog + '_title')"
            :close-label="c('close')"
            @close="dialog = null"
        >
            <form class="au-form" @submit.prevent="confirm">
                <p :class="{ 'bo-warnbox au-flat': dialog === 'approve' }">
                    {{ p(dialog + '_body') }}
                </p>
                <label v-if="dialog === 'approve'" class="au-field">
                    <span>{{ p('approve_type', { reference }) }}</span>
                    <input
                        v-model="typed"
                        type="text"
                        required
                        autocomplete="off"
                        spellcheck="false"
                        data-testid="approve-reference"
                    />
                </label>
                <label class="au-field">
                    <span>{{ dialog === 'approve' ? p('approve_note') : p('why') }}</span>
                    <textarea
                        v-model="why"
                        rows="3"
                        :required="dialog !== 'approve'"
                        :minlength="dialog === 'approve' ? undefined : 5"
                        maxlength="2000"
                        data-testid="decision-why"
                    ></textarea>
                </label>
                <p v-if="error" class="au-error" role="alert">{{ error }}</p>
                <footer>
                    <button
                        type="submit"
                        class="bo-btn"
                        :class="dialog === 'approve' ? 'danger' : 'p'"
                        :disabled="busy || (dialog === 'approve' && typed.trim() !== reference)"
                        data-testid="decision-go"
                    >
                        {{ dialog === 'approve' ? p('approve_go') : p(dialog) }}
                    </button>
                </footer>
            </form>
        </AuditDialog>
    </AuditShell>
</template>

<style>
.pv-two {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(320px, 100%), 1fr));
    gap: 14px;
    align-items: start;
}
.pv-tight th,
.pv-tight td {
    padding: 5px 8px 5px 0;
}
.pv-tight td {
    font-variant-numeric: tabular-nums;
}
.pv-kept,
.pv-stages,
.pv-path {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 12px;
}
.pv-stages {
    gap: 0;
}
.pv-stages li {
    display: grid;
    grid-template-columns: 1fr auto auto;
    gap: 12px;
    align-items: center;
    padding: 7px 0;
    border-block-end: 1px solid var(--ds-border-soft);
}
.pv-stages li:last-child {
    border: 0;
}
.pv-path {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 18px;
    counter-reset: step;
    color: var(--ds-text-muted);
}
.pv-path li::before {
    counter-increment: step;
    content: counter(step) '. ';
}
.pv-path li.past::before {
    content: '✓ ';
}
.pv-path li[aria-current] {
    color: var(--ds-text-primary);
    font-weight: 600;
}
.au-page progress {
    appearance: none;
    width: 100%;
    height: 6px;
    border: 0;
    border-radius: 999px;
    overflow: hidden;
    background: var(--ds-border);
}
.au-page progress::-webkit-progress-bar {
    background: var(--ds-border);
}
.au-page progress::-webkit-progress-value {
    background: var(--ds-accent);
}
.au-page progress::-moz-progress-bar {
    background: var(--ds-accent);
}
</style>
