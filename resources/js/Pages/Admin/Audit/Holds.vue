<script setup lang="ts">
// Doc 17 FR-10, section 8: legal holds. Before one is made, the page says how much it covers.
import { onMounted, ref, watch } from 'vue';
import AuditDialog from '../../../Components/Audit/AuditDialog.vue';
import AuditShell from '../../../Components/Audit/AuditShell.vue';
import AuditTime from '../../../Components/Audit/AuditTime.vue';
import CopyId from '../../../Components/Audit/CopyId.vue';
import PersonPicker from '../../../Components/Audit/PersonPicker.vue';
import { copy, door, fieldErrors, number, type PageProps } from '../../../Components/Audit/audit';
import { day } from '../../../Components/Audit/auditTime';
import { auditTabs } from '../../../Components/Audit/tabs';

type Covers = { count: number; exact: boolean };
type Hold = {
    id: string;
    scope: 'tenant' | 'actor' | 'object' | 'range';
    actor_id: string | null;
    actor_label: string | null;
    object_type: string | null;
    object_id: string | null;
    object_label: string | null;
    starts_on: string | null;
    ends_on: string | null;
    reason: string;
    created_by_label: string;
    created_at: string;
    released_by_label: string | null;
    released_at: string | null;
    release_reason: string | null;
    covers: Covers;
};
const props = defineProps<PageProps & { objectTypes: Record<string, string> }>();
const h = copy(props.t, 'holds');
const c = copy(props.t, 'common');

const view = ref<'active' | 'released'>('active');
const holds = ref<Hold[]>([]);
const next = ref<string | null>(null);
const state = ref<'loading' | 'ready' | 'error'>('loading');
const notice = ref('');

async function load(more = false): Promise<void> {
    if (!more) state.value = 'loading';
    const answer = await door(
        'GET',
        `/admin/audit/holds/list?state=${view.value}` +
            (more && next.value ? '&cursor=' + next.value : ''),
    );
    if (!answer.ok) {
        state.value = 'error';
        return;
    }
    const items = answer.json.items as Hold[];
    holds.value = more ? [...holds.value, ...items] : items;
    next.value = answer.json.next as string | null;
    state.value = 'ready';
}
onMounted(() => load());
watch(view, () => load());

const covers = (n: Covers): string =>
    h(n.exact ? 'covers' : 'covers_about', { count: number(n.count) });
function what(hold: Hold): string {
    if (hold.scope === 'actor') return `${h('scope_actor')}: ${hold.actor_label ?? '?'}`;
    if (hold.scope === 'object')
        return `${props.objectTypes[hold.object_type ?? ''] ?? hold.object_type}: ${hold.object_label ?? hold.object_id}`;
    return h('scope_' + hold.scope);
}

// ── a new hold ──
const EMPTY = {
    scope: 'object' as Hold['scope'],
    actor_id: undefined as string | undefined,
    object_type: '',
    object_id: '',
    starts_on: '',
    ends_on: '',
};
const creating = ref(false);
const form = ref({ ...EMPTY });
const reason = ref('');
const errors = ref<Record<string, string>>({});
const preview = ref<Covers | null>(null);

function scope(): Record<string, string> {
    const f = form.value;
    const fields: Record<string, string | undefined> = {
        scope: f.scope,
        starts_on: f.starts_on,
        ends_on: f.ends_on,
        ...(f.scope === 'actor' ? { actor_id: f.actor_id } : {}),
        ...(f.scope === 'object'
            ? { object_type: f.object_type, object_id: f.object_id.trim() }
            : {}),
    };
    return Object.fromEntries(Object.entries(fields).filter(([, v]) => v)) as Record<
        string,
        string
    >;
}
let timer = 0;
const whole = (): boolean => {
    const f = form.value;
    return (
        f.scope === 'tenant' ||
        (f.scope === 'actor' && f.actor_id !== undefined) ||
        (f.scope === 'object' && f.object_type !== '' && f.object_id.trim().length === 36) ||
        (f.scope === 'range' && f.starts_on !== '' && f.ends_on !== '')
    );
};
async function count(exact = false): Promise<void> {
    if (!whole()) return;
    const answer = await door(
        'GET',
        '/admin/audit/holds/preview?' +
            new URLSearchParams({ ...scope(), ...(exact ? { exact: '1' } : {}) }),
    );
    preview.value = answer.ok ? (answer.json as unknown as Covers) : null;
}
watch(
    form,
    () => {
        preview.value = null;
        window.clearTimeout(timer);
        timer = window.setTimeout(() => void count(), 300);
    },
    { deep: true },
);
function start(): void {
    form.value = { ...EMPTY };
    reason.value = '';
    errors.value = {};
    creating.value = true;
}
async function create(): Promise<void> {
    const answer = await door('POST', '/admin/audit/holds', { ...scope(), reason: reason.value });
    errors.value = answer.ok ? {} : { form: c('invalid'), ...fieldErrors(answer) };
    if (!answer.ok) return;
    creating.value = false;
    notice.value = h('created');
    view.value = 'active';
    await load();
}

// ── a release ──
const releasing = ref<Hold | null>(null);
async function release(): Promise<void> {
    if (!releasing.value) return;
    const answer = await door('POST', `/admin/audit/holds/${releasing.value.id}/release`, {
        reason: reason.value,
    });
    errors.value = answer.ok ? {} : { form: c('error'), ...fieldErrors(answer) };
    if (!answer.ok) return;
    releasing.value = null;
    notice.value = h('was_released');
    await load();
}
</script>

<template>
    <AuditShell
        :t="t"
        :tabs="auditTabs(t, can)"
        active="holds"
        :title="h('title')"
        :sub="h('sub')"
        :breaks="breaks"
    >
        <template #actions>
            <button
                v-if="can['audit.export']"
                type="button"
                class="bo-btn p"
                data-testid="hold-new"
                @click="start"
            >
                {{ h('create') }}
            </button>
        </template>
        <p v-if="notice" role="status" class="bo-readnote" data-testid="hold-notice">
            {{ notice }}
        </p>
        <div class="au-row" role="group" :aria-label="h('title')">
            <button
                v-for="key in ['active', 'released'] as const"
                :key="key"
                type="button"
                class="bo-btn sm"
                :class="{ p: view === key }"
                :aria-pressed="view === key"
                :data-testid="'holds-' + key"
                @click="view = key"
            >
                {{ h(key) }}
            </button>
        </div>

        <p v-if="state === 'loading'" role="status" class="au-card au-pad">{{ c('loading') }}</p>
        <div v-else-if="state === 'error'" class="au-card bo-empty" role="alert">
            <b>{{ c('error') }}</b>
            <button type="button" class="bo-btn" @click="load()">{{ c('retry') }}</button>
        </div>
        <div v-else-if="holds.length === 0" class="au-card bo-empty" data-testid="holds-empty">
            <b>{{ view === 'active' ? h('empty') : h('empty_released') }}</b>
            <span v-if="view === 'active'">{{ h('empty_hint') }}</span>
        </div>
        <div v-else class="au-card au-scroll">
            <table class="au-table" data-testid="holds-table">
                <caption class="sr-only">
                    {{
                        h('table')
                    }}
                </caption>
                <thead>
                    <tr>
                        <th scope="col">{{ h('scope') }}</th>
                        <th scope="col">{{ c('reason') }}</th>
                        <th scope="col">{{ h('since') }}</th>
                        <th scope="col">
                            <span class="sr-only">{{ h('release') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="hold in holds" :key="hold.id" :data-hold="hold.scope">
                        <th scope="row">
                            {{ what(hold) }}
                            <p v-if="hold.starts_on || hold.ends_on" class="au-plain">
                                {{
                                    h('period', {
                                        from: hold.starts_on ? day(hold.starts_on) : '…',
                                        to: hold.ends_on ? day(hold.ends_on) : '…',
                                    })
                                }}
                            </p>
                            <p class="au-muted au-plain">
                                {{ covers(hold.covers) }}
                            </p>
                        </th>
                        <td>
                            <p class="au-reason">{{ hold.reason }}</p>
                            <p v-if="hold.release_reason" class="au-reason au-muted">
                                {{ hold.release_reason }}
                            </p>
                            <CopyId :value="hold.id" :t="t" />
                        </td>
                        <td>
                            <AuditTime
                                :at="hold.created_at"
                                :timezone="timezone"
                                :label="c('utc')"
                            />
                            <p class="au-muted">
                                {{ h('created_by', { name: hold.created_by_label }) }}
                            </p>
                            <template v-if="hold.released_at">
                                <AuditTime
                                    :at="hold.released_at"
                                    :timezone="timezone"
                                    :label="c('utc')"
                                />
                                <p class="au-muted">
                                    {{ h('released_by', { name: hold.released_by_label ?? '' }) }}
                                </p>
                            </template>
                        </td>
                        <td>
                            <button
                                v-if="can['audit.export'] && hold.released_at === null"
                                type="button"
                                class="bo-btn sm"
                                data-testid="hold-release"
                                @click="((releasing = hold), (reason = ''), (errors = {}))"
                            >
                                {{ h('release') }}
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="next" class="au-pad">
                <button type="button" class="bo-btn" @click="load(true)">{{ c('more') }}</button>
            </p>
        </div>

        <AuditDialog
            v-if="creating"
            :title="h('create')"
            :close-label="c('cancel')"
            @close="creating = false"
        >
            <form class="au-form" data-testid="hold-form" @submit.prevent="create">
                <fieldset class="au-choices">
                    <legend class="au-legend">{{ h('scope') }}</legend>
                    <label
                        v-for="key in ['object', 'actor', 'range', 'tenant'] as const"
                        :key="key"
                        class="au-check"
                        ><input
                            v-model="form.scope"
                            type="radio"
                            :value="key"
                            name="scope"
                            :data-testid="'scope-' + key"
                        />{{ h('scope_' + key) }}</label
                    >
                </fieldset>
                <PersonPicker
                    v-if="form.scope === 'actor'"
                    v-model="form.actor_id"
                    :t="t"
                    :label="h('actor')"
                    :empty="'…'"
                />
                <div v-if="form.scope === 'object'" class="au-row au-top">
                    <label class="au-field">
                        <span>{{ h('object_type') }}</span>
                        <select v-model="form.object_type" required data-testid="hold-object-type">
                            <option v-for="(label, key) in objectTypes" :key="key" :value="key">
                                {{ label }}
                            </option>
                        </select>
                    </label>
                    <label class="au-field au-grow">
                        <span>{{ h('object_id') }}</span>
                        <input
                            v-model="form.object_id"
                            type="text"
                            required
                            :aria-invalid="errors.object_id !== undefined"
                            data-testid="hold-object-id"
                        />
                        <span class="au-muted au-plain">{{ h('object_id_hint') }}</span>
                    </label>
                </div>
                <div class="au-row">
                    <label class="au-field">
                        <span>{{ h('from') }}</span>
                        <input
                            v-model="form.starts_on"
                            type="date"
                            :required="form.scope === 'range'"
                            data-testid="hold-from"
                        />
                    </label>
                    <label class="au-field">
                        <span>{{ h('to') }}</span>
                        <input
                            v-model="form.ends_on"
                            type="date"
                            :min="form.starts_on"
                            :required="form.scope === 'range'"
                            data-testid="hold-to"
                        />
                    </label>
                    <span v-if="form.scope !== 'range'" class="au-muted">{{
                        h('days_optional')
                    }}</span>
                </div>
                <div class="bo-note au-flat" role="status" data-testid="hold-preview">
                    <b>{{ h('preview') }}</b
                    ><br />
                    <template v-if="preview">
                        {{ covers(preview) }}
                        <button
                            v-if="!preview.exact"
                            type="button"
                            class="bo-link"
                            @click="count(true)"
                        >
                            {{ h('count_exactly') }}
                        </button>
                    </template>
                    <template v-else>…</template><br />
                    {{ h('grows') }}
                </div>
                <label class="au-field">
                    <span>{{ h('reason_label') }}</span>
                    <textarea
                        v-model="reason"
                        rows="3"
                        required
                        minlength="5"
                        maxlength="2000"
                        :aria-invalid="errors.reason !== undefined"
                        data-testid="hold-reason"
                    ></textarea>
                    <span class="au-muted au-plain">{{ c('reason_hint') }}</span>
                </label>
                <p v-for="(text, key) in errors" :key="key" class="au-error" role="alert">
                    {{ text }}
                </p>
                <footer>
                    <button type="submit" class="bo-btn p" data-testid="hold-create">
                        {{ h('confirm') }}
                    </button>
                </footer>
            </form>
        </AuditDialog>

        <AuditDialog
            v-if="releasing"
            :title="h('release_title')"
            :close-label="c('cancel')"
            @close="releasing = null"
        >
            <form class="au-form" @submit.prevent="release">
                <p>
                    <b>{{ what(releasing) }}</b
                    ><br />{{ covers(releasing.covers) }}
                </p>
                <p class="bo-warnbox">{{ h('release_body') }}</p>
                <label class="au-field">
                    <span>{{ h('release_reason') }}</span>
                    <textarea
                        v-model="reason"
                        rows="3"
                        required
                        minlength="5"
                        maxlength="2000"
                        data-testid="release-reason"
                    ></textarea>
                    <span class="au-muted au-plain">{{ c('reason_hint') }}</span>
                </label>
                <p v-for="(text, key) in errors" :key="key" class="au-error" role="alert">
                    {{ text }}
                </p>
                <footer>
                    <button type="submit" class="bo-btn danger" data-testid="release-confirm">
                        {{ h('release') }}
                    </button>
                </footer>
            </form>
        </AuditDialog>
    </AuditShell>
</template>
