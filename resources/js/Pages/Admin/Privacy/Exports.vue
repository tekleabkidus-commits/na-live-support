<script setup lang="ts">
// Doc 17 FR-14, section 8: a customer's data as a package. The page says how far the work is and
// how the package is handed over; the system itself sends nothing to the customer.
import { onBeforeUnmount, onMounted, ref } from 'vue';
import AuditDialog from '../../../Components/Audit/AuditDialog.vue';
import AuditShell from '../../../Components/Audit/AuditShell.vue';
import AuditTime from '../../../Components/Audit/AuditTime.vue';
import { copy, door, number, type Copy } from '../../../Components/Audit/audit';
import { privacyTabs } from '../../../Components/Audit/tabs';
import FindCustomer, { type Found } from '../../../Components/Privacy/FindCustomer.vue';
import StatusChip from '../../../Components/Privacy/StatusChip.vue';

type Export = {
    id: string;
    customer_id: string;
    customer: string | null;
    code: string;
    requested_by_label: string;
    status: string;
    stage: string | null;
    counts: Record<string, number> | null;
    error_reference: string | null;
    files: number;
    mine: boolean;
    created_at: string;
    expires_at: string | null;
};
type File = { name: string; bytes: number | null; url: string | null };
const props = defineProps<{
    t: Copy;
    can: Record<string, boolean>;
    timezone: string;
    pdfRows: number;
    days: number;
}>();
const x = copy(props.t, 'exports');
const c = copy(props.t, 'common');
const section = copy(props.t, 'exports.part');
const steps = (props.t.exports as { hand_over_steps: string[] }).hand_over_steps.map((step) =>
    step.replace(':days', number(props.days)),
);

const items = ref<Export[]>([]);
const next = ref<string | null>(null);
const state = ref<'loading' | 'ready' | 'error'>('loading');
const notice = ref('');
let timer = 0;

async function load(): Promise<void> {
    window.clearTimeout(timer);
    const answer = await door('GET', '/admin/privacy/exports/list');
    if (!answer.ok) {
        state.value = 'error';
        return;
    }
    items.value = answer.json.items as Export[];
    next.value = answer.json.next as string | null;
    state.value = 'ready';
    if (items.value.some((i) => i.status === 'queued' || i.status === 'running'))
        timer = window.setTimeout(load, 2500);
}
async function more(): Promise<void> {
    const answer = await door('GET', '/admin/privacy/exports/list?cursor=' + next.value);
    if (!answer.ok) return;
    items.value = [...items.value, ...(answer.json.items as Export[])];
    next.value = answer.json.next as string | null;
}
onMounted(load);
onBeforeUnmount(() => window.clearTimeout(timer));

const creating = ref(false);
const chosen = ref<Found | null>(null);
const error = ref('');
async function make(customerId: string): Promise<boolean> {
    const answer = await door('POST', '/admin/privacy/exports', { customer_id: customerId });
    error.value = answer.ok
        ? ''
        : String(answer.status === 409 ? answer.json.detail : c('offline'));
    if (!answer.ok) return false;
    notice.value = x('started');
    await load();
    return true;
}
async function start(): Promise<void> {
    if (chosen.value && (await make(chosen.value.id))) creating.value = false;
}
async function again(item: Export): Promise<void> {
    if (!(await make(item.customer_id))) notice.value = error.value;
}

async function fetchPackage(item: Export): Promise<void> {
    const answer = await door('GET', `/admin/privacy/exports/${item.id}/download`);
    if (answer.ok) window.location.assign(String(answer.json.url));
    else await load();
}
const listing = ref<Export | null>(null);
const files = ref<File[] | null>(null);
const from = ref<number | null>(null);
const minutes = ref(0);
async function showFiles(item: Export, start = 0): Promise<void> {
    if (start === 0) files.value = null;
    listing.value = item;
    error.value = '';
    const answer = await door('GET', `/admin/privacy/exports/${item.id}/files?from=${start}`);
    if (!answer.ok) {
        error.value = c('error');
        return;
    }
    files.value = [...(files.value ?? []), ...(answer.json.items as File[])];
    from.value = answer.json.next as number | null;
    minutes.value = answer.json.minutes as number;
}
const contents = (item: Export): string =>
    Object.entries(item.counts ?? {})
        .filter(([, count]) => count > 0)
        .map(([key, count]) => `${section(key)}: ${number(count)}`)
        .join(' · ');
const failure = (item: Export): string =>
    ['erased', 'no_permission'].includes(item.error_reference ?? '')
        ? x('failed.' + item.error_reference)
        : x('failed.other', { reference: item.error_reference ?? '?' });
</script>

<template>
    <AuditShell
        :t="t"
        section="privacy"
        :tabs="privacyTabs(t, can)"
        active="exports"
        :title="x('title')"
        :sub="x('sub')"
    >
        <template #actions>
            <button
                type="button"
                class="bo-btn p"
                data-testid="package-new"
                @click="((creating = true), (chosen = null), (error = ''))"
            >
                {{ x('new') }}
            </button>
        </template>
        <p v-if="notice" role="status" class="bo-readnote au-flat" data-testid="package-notice">
            {{ notice }}
        </p>

        <p v-if="state === 'loading'" role="status" class="au-card au-pad">{{ c('loading') }}</p>
        <div v-else-if="state === 'error'" class="au-card bo-empty" role="alert">
            <b>{{ c('error') }}</b>
            <button type="button" class="bo-btn" @click="load()">{{ c('retry') }}</button>
        </div>
        <div v-else-if="items.length === 0" class="au-card bo-empty" data-testid="packages-empty">
            <b>{{ x('empty') }}</b
            ><span>{{ x('empty_hint') }}</span>
        </div>
        <div v-else class="au-card au-scroll">
            <table class="au-table" data-testid="packages-table">
                <caption class="sr-only">
                    {{
                        x('table')
                    }}
                </caption>
                <thead>
                    <tr>
                        <th scope="col">{{ c('customer') }}</th>
                        <th scope="col">{{ x('asked') }}</th>
                        <th scope="col">{{ x('state') }}</th>
                        <th scope="col">{{ x('contents') }}</th>
                        <th scope="col">
                            <span class="sr-only">{{ x('download') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in items" :key="item.id" :data-status="item.status">
                        <th scope="row">
                            {{ item.customer ?? c('unknown') }}
                            <p class="au-muted au-plain pv-code">{{ item.code }}</p>
                        </th>
                        <td>
                            {{ item.requested_by_label }}
                            <p class="au-muted">
                                <AuditTime
                                    :at="item.created_at"
                                    :timezone="timezone"
                                    :label="c('utc')"
                                />
                            </p>
                        </td>
                        <td>
                            <StatusChip :status="item.status" :t="t" group="exports.status" />
                            <p v-if="item.status === 'running' && item.stage" class="au-muted">
                                {{
                                    item.stage === 'document'
                                        ? x('document')
                                        : x('collecting', { what: section(item.stage) })
                                }}
                            </p>
                            <p v-if="item.status === 'failed'" class="au-error">
                                {{ failure(item) }}
                            </p>
                            <p v-if="item.status === 'ready' && item.expires_at" class="au-muted">
                                {{ x('until').split(':time')[0]
                                }}<AuditTime
                                    :at="item.expires_at"
                                    :timezone="timezone"
                                    :label="c('utc')"
                                />{{ x('until').split(':time')[1] }}
                            </p>
                        </td>
                        <td class="pv-wide">{{ contents(item) }}</td>
                        <td>
                            <div v-if="item.status === 'ready' && item.mine" class="au-row">
                                <button
                                    type="button"
                                    class="bo-btn sm"
                                    data-testid="package-download"
                                    @click="fetchPackage(item)"
                                >
                                    {{ x('download') }}
                                </button>
                                <button
                                    v-if="item.files > 0"
                                    type="button"
                                    class="bo-btn sm"
                                    data-testid="package-files"
                                    @click="showFiles(item)"
                                >
                                    {{ x('files', { count: number(item.files) }) }}
                                </button>
                            </div>
                            <span v-else-if="item.status === 'ready'" class="au-muted">{{
                                x('yours_only', { name: item.requested_by_label })
                            }}</span>
                            <button
                                v-else-if="
                                    item.status === 'expired' ||
                                    (item.status === 'failed' && item.error_reference !== 'erased')
                                "
                                type="button"
                                class="bo-btn sm"
                                @click="again(item)"
                            >
                                {{ x('again') }}
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="next" class="au-pad">
                <button type="button" class="bo-btn" @click="more">{{ c('more') }}</button>
            </p>
        </div>

        <section class="au-card au-pad" data-testid="hand-over">
            <h4 class="au-title">{{ x('hand_over') }}</h4>
            <ol class="pv-steps">
                <li v-for="step in steps" :key="step">{{ step }}</li>
            </ol>
            <p class="au-muted">{{ x('pdf_note', { rows: number(pdfRows) }) }}</p>
        </section>

        <AuditDialog
            v-if="creating"
            :title="x('form_title')"
            :close-label="c('cancel')"
            @close="creating = false"
        >
            <p>{{ x('form_lead') }}</p>
            <FindCustomer
                v-if="chosen === null"
                :t="t"
                door="/admin/privacy/exports/customers"
                @choose="(customer) => (chosen = customer)"
            />
            <form v-else class="au-form" @submit.prevent="start">
                <p class="pv-chosen">
                    <span
                        ><b>{{ chosen.name ?? c('unknown') }}</b>
                        <span class="au-muted"> {{ chosen.code }}</span></span
                    >
                    <button type="button" class="bo-btn sm" @click="chosen = null">
                        {{ copy(t, 'erasures')('change') }}
                    </button>
                </p>
                <p v-if="error" class="au-error" role="alert">{{ error }}</p>
                <footer>
                    <button type="submit" class="bo-btn p" data-testid="package-start">
                        {{ x('start') }}
                    </button>
                </footer>
            </form>
        </AuditDialog>

        <AuditDialog
            v-if="listing"
            :title="x('files_title')"
            :close-label="c('close')"
            @close="listing = null"
        >
            <p v-if="error" class="au-error" role="alert">{{ error }}</p>
            <p v-else-if="files === null" role="status">{{ c('loading') }}</p>
            <template v-else>
                <p>{{ x('files_lead', { minutes: number(minutes) }) }}</p>
                <ul class="pv-found" data-testid="package-file-list">
                    <li v-for="file in files" :key="file.name" class="pv-file">
                        <a v-if="file.url" :href="file.url" rel="noreferrer">{{ file.name }}</a>
                        <span v-else>{{ file.name }}</span>
                        <span v-if="file.url === null" class="au-muted">{{
                            x('file_blocked')
                        }}</span>
                        <span v-else-if="file.bytes !== null" class="au-muted"
                            >{{ number(Math.ceil(file.bytes / 1024)) }} KB</span
                        >
                    </li>
                </ul>
                <p v-if="from !== null">
                    <button type="button" class="bo-btn" @click="showFiles(listing, from)">
                        {{ c('more') }}
                    </button>
                </p>
            </template>
        </AuditDialog>
    </AuditShell>
</template>

<style>
.au-table .pv-wide {
    min-width: 180px;
}
.pv-steps {
    list-style: decimal;
    margin: 8px 0;
    padding-inline-start: 20px;
    display: grid;
    gap: 4px;
}
.pv-file {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 8px 12px;
}
</style>
