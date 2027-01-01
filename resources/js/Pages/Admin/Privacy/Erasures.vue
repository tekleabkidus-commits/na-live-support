<script setup lang="ts">
// Doc 17 FR-15, section 8: requests to erase a customer's data. Making one erases nothing.
import { onMounted, ref, watch } from 'vue';
import AuditDialog from '../../../Components/Audit/AuditDialog.vue';
import AuditShell from '../../../Components/Audit/AuditShell.vue';
import AuditTime from '../../../Components/Audit/AuditTime.vue';
import { copy, door, fieldErrors, number, type Copy } from '../../../Components/Audit/audit';
import { when } from '../../../Components/Audit/auditTime';
import { privacyTabs } from '../../../Components/Audit/tabs';
import FindCustomer, { type Found } from '../../../Components/Privacy/FindCustomer.vue';
import StatusChip from '../../../Components/Privacy/StatusChip.vue';

type Row = {
    id: string;
    reference: string;
    customer: { id: string; name: string | null; code: string; erased: boolean };
    source: string;
    scope: string;
    status: string;
    requested_by: string;
    requested_at: string;
};
type Conversation = {
    id: string;
    channel: string;
    messages: number;
    last_at: string | null;
    tickets: string | null;
};
type Subject = {
    id: string;
    name: string | null;
    state: 'erased' | 'running' | null;
    open_request: { id: string; reference: string } | null;
    conversations: Conversation[];
};
const props = defineProps<{
    t: Copy;
    can: Record<string, boolean>;
    timezone: string;
    customer: string | null;
}>();
const e = copy(props.t, 'erasures');
const c = copy(props.t, 'common');
const word = copy(props.t);
const channel = copy(props.t, 'package.word');

const view = ref<'open' | 'closed'>('open');
const rows = ref<Row[]>([]);
const next = ref<string | null>(null);
const state = ref<'loading' | 'ready' | 'error'>('loading');
const notice = ref('');

async function load(more = false): Promise<void> {
    if (!more) state.value = 'loading';
    const answer = await door(
        'GET',
        `/admin/privacy/erasures/list?state=${view.value}` +
            (more && next.value ? '&cursor=' + next.value : ''),
    );
    if (!answer.ok) {
        state.value = 'error';
        return;
    }
    const items = answer.json.items as Row[];
    rows.value = more ? [...rows.value, ...items] : items;
    next.value = answer.json.next as string | null;
    state.value = 'ready';
}
watch(view, () => load());

// ── a new request ──
const creating = ref(false);
const subject = ref<Subject | null>(null);
const form = ref({ source: 'customer_request', scope: 'full', notes: '' });
const chosen = ref<string[]>([]);
const errors = ref<Record<string, string>>({});
const busy = ref(false);

function start(): void {
    subject.value = null;
    form.value = { source: 'customer_request', scope: 'full', notes: '' };
    chosen.value = [];
    errors.value = {};
    creating.value = true;
}
async function choose(customer: Pick<Found, 'id'>): Promise<void> {
    const answer = await door('GET', '/admin/privacy/customers/' + customer.id);
    errors.value = answer.ok ? {} : { form: c('error') };
    if (answer.ok) subject.value = answer.json as unknown as Subject;
}
async function send(): Promise<void> {
    if (!subject.value) return;
    busy.value = true;
    const answer = await door('POST', '/admin/privacy/erasures', {
        customer_id: subject.value.id,
        ...form.value,
        ...(form.value.scope === 'conversations' ? { conversations: chosen.value } : {}),
    });
    busy.value = false;
    errors.value = answer.ok
        ? {}
        : {
              form: String(answer.status === 409 ? answer.json.detail : c('offline')),
              ...(answer.status === 422 ? { form: c('invalid') } : {}),
              ...fieldErrors(answer),
          };
    if (!answer.ok) return;
    creating.value = false;
    notice.value = e('sent', { reference: String(answer.json.reference) });
    view.value = 'open';
    await load();
}
onMounted(() => {
    void load();
    if (props.customer) {
        start();
        void choose({ id: props.customer });
    }
});
const conversation = (item: Conversation): string =>
    [
        e('conversation', {
            channel: channel(item.channel) || item.channel,
            count: number(item.messages),
        }),
        item.last_at ? e('last', { time: when(item.last_at, props.timezone) }) : '',
        item.tickets ? e('tickets', { list: item.tickets }) : '',
    ]
        .filter(Boolean)
        .join(' · ');
</script>

<template>
    <AuditShell
        :t="t"
        section="privacy"
        :tabs="privacyTabs(t, can)"
        active="erasures"
        :title="e('title')"
        :sub="e('sub')"
    >
        <template #actions>
            <button type="button" class="bo-btn p" data-testid="erasure-new" @click="start">
                {{ e('new') }}
            </button>
        </template>
        <p v-if="notice" role="status" class="bo-readnote" data-testid="erasure-notice">
            {{ notice }}
        </p>
        <div class="au-row" role="group" :aria-label="e('title')">
            <button
                v-for="key in ['open', 'closed'] as const"
                :key="key"
                type="button"
                class="bo-btn sm"
                :class="{ p: view === key }"
                :aria-pressed="view === key"
                :data-testid="'erasures-' + key"
                @click="view = key"
            >
                {{ e(key) }}
            </button>
        </div>

        <p v-if="state === 'loading'" role="status" class="au-card au-pad">{{ c('loading') }}</p>
        <div v-else-if="state === 'error'" class="au-card bo-empty" role="alert">
            <b>{{ c('error') }}</b>
            <button type="button" class="bo-btn" @click="load()">{{ c('retry') }}</button>
        </div>
        <div v-else-if="rows.length === 0" class="au-card bo-empty" data-testid="erasures-empty">
            <b>{{ e('empty_' + view) }}</b>
            <span v-if="view === 'open'">{{ e('empty_hint') }}</span>
        </div>
        <div v-else class="au-card au-scroll">
            <table class="au-table" data-testid="erasures-table">
                <caption class="sr-only">
                    {{
                        e('table')
                    }}
                </caption>
                <thead>
                    <tr>
                        <th scope="col">{{ e('reference') }}</th>
                        <th scope="col">{{ c('customer') }}</th>
                        <th scope="col">{{ e('asked') }}</th>
                        <th scope="col">{{ e('status') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.id" :data-status="row.status">
                        <th scope="row">
                            <a class="pv-code" :href="'/admin/privacy/erasures/' + row.id">{{
                                row.reference
                            }}</a>
                        </th>
                        <td>
                            {{ row.customer.name ?? c('unknown') }}
                            <p class="au-muted pv-code">{{ row.customer.code }}</p>
                        </td>
                        <td>
                            {{ word('source.' + row.source) }}
                            <p class="au-muted">
                                {{ row.requested_by }},
                                <AuditTime
                                    :at="row.requested_at"
                                    :timezone="timezone"
                                    :label="c('utc')"
                                />
                            </p>
                            <p v-if="row.scope !== 'full'" class="au-muted">
                                {{ word('scope.' + row.scope) }}
                            </p>
                        </td>
                        <td><StatusChip :status="row.status" :t="t" /></td>
                    </tr>
                </tbody>
            </table>
            <p v-if="next" class="au-pad">
                <button type="button" class="bo-btn" @click="load(true)">{{ c('more') }}</button>
            </p>
        </div>

        <AuditDialog
            v-if="creating"
            :title="e('form_title')"
            :close-label="c('cancel')"
            @close="creating = false"
        >
            <p class="bo-warnbox">{{ e('form_lead') }}</p>
            <FindCustomer
                v-if="subject === null"
                :t="t"
                door="/admin/privacy/customers"
                @choose="choose"
            />
            <form v-else class="au-form" data-testid="erasure-form" @submit.prevent="send">
                <p class="pv-chosen">
                    <b>{{ subject.name ?? c('unknown') }}</b>
                    <button type="button" class="bo-btn sm" @click="subject = null">
                        {{ e('change') }}
                    </button>
                </p>
                <p v-if="subject.open_request" class="au-error" data-testid="erasure-already">
                    {{ e('already', { reference: subject.open_request.reference }) }}
                    <a :href="'/admin/privacy/erasures/' + subject.open_request.id">{{
                        e('show')
                    }}</a>
                </p>
                <p v-else-if="subject.state === 'erased'" class="au-error">{{ e('gone') }}</p>
                <template v-else>
                    <fieldset class="au-choices">
                        <legend class="au-legend">{{ e('source') }}</legend>
                        <label
                            v-for="key in ['customer_request', 'regulator', 'operator_policy']"
                            :key="key"
                            class="au-check"
                            ><input
                                v-model="form.source"
                                type="radio"
                                name="source"
                                :value="key"
                                :data-testid="'source-' + key"
                            />{{ word('source.' + key) }}</label
                        >
                    </fieldset>
                    <fieldset class="au-choices">
                        <legend class="au-legend">{{ e('scope') }}</legend>
                        <label v-for="key in ['full', 'conversations']" :key="key" class="au-check"
                            ><input
                                v-model="form.scope"
                                type="radio"
                                name="scope"
                                :value="key"
                                :data-testid="'scope-' + key"
                            /><span
                                >{{ word('scope.' + key) }}<br /><span class="au-muted">{{
                                    e(`scope_${key}_hint`)
                                }}</span></span
                            ></label
                        >
                    </fieldset>
                    <fieldset v-if="form.scope === 'conversations'" class="au-choices">
                        <legend class="au-legend">{{ e('choose') }}</legend>
                        <p v-if="subject.conversations.length === 0" class="au-muted">
                            {{ e('no_conversations') }}
                        </p>
                        <label v-for="item in subject.conversations" :key="item.id" class="au-check"
                            ><input
                                v-model="chosen"
                                type="checkbox"
                                :value="item.id"
                                data-testid="erasure-conversation"
                            />{{ conversation(item) }}</label
                        >
                    </fieldset>
                    <label class="au-field">
                        <span>{{ e('notes') }}</span>
                        <textarea
                            v-model="form.notes"
                            rows="3"
                            required
                            minlength="5"
                            maxlength="2000"
                            :aria-invalid="errors.notes !== undefined"
                            data-testid="erasure-notes"
                        ></textarea>
                        <span class="au-muted au-plain">{{ e('notes_hint') }}</span>
                    </label>
                    <p v-for="(text, key) in errors" :key="key" class="au-error" role="alert">
                        {{ text }}
                    </p>
                    <footer>
                        <button
                            type="submit"
                            class="bo-btn p"
                            :disabled="
                                busy || (form.scope === 'conversations' && chosen.length === 0)
                            "
                            data-testid="erasure-send"
                        >
                            {{ e('send') }}
                        </button>
                    </footer>
                </template>
            </form>
        </AuditDialog>
    </AuditShell>
</template>
