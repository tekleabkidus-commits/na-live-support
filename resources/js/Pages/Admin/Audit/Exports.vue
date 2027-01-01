<script setup lang="ts">
// Doc 17 FR-17, section 8: exports of the audit log. The list looks again by itself while one is
// being built, and stops when none is.
import { onBeforeUnmount, onMounted, ref } from 'vue';
import AuditDialog from '../../../Components/Audit/AuditDialog.vue';
import AuditShell from '../../../Components/Audit/AuditShell.vue';
import AuditTime from '../../../Components/Audit/AuditTime.vue';
import CopyId from '../../../Components/Audit/CopyId.vue';
import {
    copy,
    door,
    fieldErrors,
    number,
    type Filters,
    type PageProps,
} from '../../../Components/Audit/audit';
import { absolute } from '../../../Components/Audit/auditTime';
import { auditTabs } from '../../../Components/Audit/tabs';

type Export = {
    id: string;
    requested_by: string;
    requested_by_label: string;
    source: string;
    formats: string[];
    /** null: somebody else's question, about what this reader may not know of */
    params: { filters: Filters; investigation?: { id: string; name: string } } | null;
    with_verification: boolean;
    status: 'queued' | 'running' | 'ready' | 'failed' | 'expired';
    entry_count: number | null;
    manifest: { sha256: string } | null;
    error_reference: string | null;
    created_at: string;
    expires_at: string | null;
};
const props = defineProps<
    PageProps & {
        userId: string;
        pdfEntries: number;
        prefill: { source?: string; investigation?: string; filters: Filters };
    }
>();
const x = copy(props.t, 'exports');
const c = copy(props.t, 'common');

const items = ref<Export[]>([]);
const next = ref<string | null>(null);
const state = ref<'loading' | 'ready' | 'error'>('loading');
const notice = ref('');
let timer = 0;

async function load(): Promise<void> {
    const answer = await door('GET', '/admin/audit/exports/list');
    window.clearTimeout(timer);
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
    const answer = await door('GET', '/admin/audit/exports/list?cursor=' + next.value);
    if (!answer.ok) return;
    items.value = [...items.value, ...(answer.json.items as Export[])];
    next.value = answer.json.next as string | null;
}
onMounted(() => {
    void load();
    if (props.prefill.source) creating.value = true;
});
onBeforeUnmount(() => window.clearTimeout(timer));

// ── a new one ──
const creating = ref(false);
const source = ref(props.prefill.source ?? 'filters');
const formats = ref<string[]>(['csv', 'pdf']);
const verification = ref(true);
const errors = ref<Record<string, string>>({});
const busy = ref(false);
async function ask(body: Record<string, unknown>): Promise<boolean> {
    busy.value = true;
    const answer = await door('POST', '/admin/audit/exports', body);
    busy.value = false;
    errors.value = answer.ok ? {} : { form: c('error'), ...fieldErrors(answer) };
    if (answer.ok) {
        notice.value = x('started');
        await load();
    }
    return answer.ok;
}
async function create(): Promise<void> {
    const done = await ask({
        source: source.value,
        formats: source.value === 'verification' ? ['pdf'] : formats.value,
        filters: source.value === 'investigation' ? {} : props.prefill.filters,
        investigation: source.value === 'investigation' ? props.prefill.investigation : undefined,
        with_verification: verification.value,
    });
    if (done) creating.value = false;
}
function again(item: Export): void {
    void ask({
        source: item.source,
        formats: item.formats,
        filters: item.params?.filters ?? {},
        investigation: item.params?.investigation?.id,
        with_verification: item.with_verification,
    });
}
async function download(item: Export): Promise<void> {
    const answer = await door('POST', `/admin/audit/exports/${item.id}/download`);
    if (answer.ok) window.location.assign(String(answer.json.url));
    else await load();
}
const LOOKS: Record<string, string> = {
    ready: 'ok',
    failed: 'bad',
    running: 'warn',
    queued: 'warn',
};
</script>

<template>
    <AuditShell
        :t="t"
        :tabs="auditTabs(t, can)"
        active="exports"
        :title="x('title')"
        :sub="x('sub')"
        :breaks="breaks"
    >
        <template #actions>
            <button
                type="button"
                class="bo-btn p"
                data-testid="export-new"
                @click="creating = true"
            >
                {{ x('create') }}
            </button>
        </template>
        <p v-if="notice" role="status" class="bo-readnote" data-testid="export-notice">
            {{ notice }}
        </p>

        <p v-if="state === 'loading'" role="status" class="au-card au-pad">{{ c('loading') }}</p>
        <div v-else-if="state === 'error'" class="au-card bo-empty" role="alert">
            <b>{{ c('error') }}</b>
            <button type="button" class="bo-btn" @click="load">{{ c('retry') }}</button>
        </div>
        <div v-else-if="items.length === 0" class="au-card bo-empty" data-testid="exports-empty">
            <b>{{ x('empty') }}</b>
        </div>
        <div v-else class="au-card au-scroll">
            <table class="au-table" data-testid="exports-table">
                <caption class="sr-only">
                    {{
                        x('table')
                    }}
                </caption>
                <thead>
                    <tr>
                        <th scope="col">{{ x('source') }}</th>
                        <th scope="col">{{ x('by') }}</th>
                        <th scope="col">{{ x('when') }}</th>
                        <th scope="col">{{ x('status') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in items" :key="item.id" :data-export="item.status">
                        <th scope="row">
                            {{ item.params?.investigation?.name ?? x(item.source) }}
                            <p class="au-muted au-plain">
                                {{ item.formats.join(', ').toUpperCase() }}
                                <template
                                    v-if="
                                        item.entry_count !== null && item.source !== 'verification'
                                    "
                                >
                                    ·
                                    {{
                                        x('entries', { count: number(item.entry_count) })
                                    }}</template
                                >
                            </p>
                        </th>
                        <td>{{ item.requested_by_label }}</td>
                        <td>
                            <AuditTime
                                :at="item.created_at"
                                :timezone="timezone"
                                :label="c('utc')"
                            />
                        </td>
                        <td>
                            <span class="bo-chip" :class="LOOKS[item.status]" role="status">{{
                                x(item.status)
                            }}</span>
                            <div v-if="item.status === 'ready'" class="au-under">
                                <button
                                    v-if="item.requested_by === userId"
                                    type="button"
                                    class="bo-btn sm au-start"
                                    data-testid="export-download"
                                    @click="download(item)"
                                >
                                    {{ x('download') }}
                                </button>
                                <span v-else class="au-muted">{{
                                    x('only_owner', { name: item.requested_by_label })
                                }}</span>
                                <span class="au-muted">{{
                                    x('ready_until', {
                                        time: absolute(item.expires_at ?? '', timezone),
                                    })
                                }}</span>
                                <span v-if="item.manifest" class="au-muted"
                                    >{{ x('manifest') }}
                                    <CopyId :value="item.manifest.sha256" :t="t"
                                /></span>
                            </div>
                            <div v-else-if="item.status === 'failed'" class="au-under">
                                {{
                                    item.error_reference === 'no_permission'
                                        ? x('no_permission')
                                        : x('failed_hint', {
                                              reference: item.error_reference ?? '',
                                          })
                                }}
                                <button
                                    type="button"
                                    class="bo-link"
                                    :disabled="busy"
                                    @click="again(item)"
                                >
                                    {{ x('again') }}
                                </button>
                            </div>
                            <div v-else-if="item.status === 'expired'" class="au-under">
                                {{ x('expired_hint') }}
                                <button
                                    type="button"
                                    class="bo-link"
                                    :disabled="busy"
                                    @click="again(item)"
                                >
                                    {{ x('again') }}
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="next" class="au-pad">
                <button type="button" class="bo-btn" @click="more">{{ c('more') }}</button>
            </p>
        </div>

        <AuditDialog
            v-if="creating"
            :title="x('create')"
            :close-label="c('cancel')"
            @close="creating = false"
        >
            <form class="au-form" data-testid="export-form" @submit.prevent="create">
                <fieldset class="au-choices">
                    <legend class="au-legend">{{ x('source') }}</legend>
                    <label v-if="prefill.source === 'investigation'" class="au-check"
                        ><input v-model="source" type="radio" value="investigation" />{{
                            x('investigation')
                        }}</label
                    >
                    <label class="au-check"
                        ><input v-model="source" type="radio" value="filters" />{{
                            Object.keys(prefill.filters).length ? x('filters') : x('all')
                        }}</label
                    >
                    <label class="au-check"
                        ><input
                            v-model="source"
                            type="radio"
                            value="verification"
                            data-testid="export-verification"
                        />{{ x('verification') }}</label
                    >
                </fieldset>
                <fieldset v-if="source !== 'verification'" class="au-choices">
                    <legend class="au-legend">{{ x('format') }}</legend>
                    <label class="au-check"
                        ><input v-model="formats" type="checkbox" value="csv" />{{
                            x('csv')
                        }}</label
                    >
                    <label class="au-check"
                        ><input v-model="formats" type="checkbox" value="pdf" />{{
                            x('pdf', { count: number(pdfEntries) })
                        }}</label
                    >
                    <label class="au-check"
                        ><input v-model="verification" type="checkbox" />{{
                            x('with_verification')
                        }}</label
                    >
                </fieldset>
                <p v-for="(text, key) in errors" :key="key" class="au-error" role="alert">
                    {{ text }}
                </p>
                <footer>
                    <button
                        type="submit"
                        class="bo-btn p"
                        :disabled="busy || (source !== 'verification' && formats.length === 0)"
                        data-testid="export-start"
                    >
                        {{ x('start') }}
                    </button>
                </footer>
            </form>
        </AuditDialog>
    </AuditShell>
</template>
