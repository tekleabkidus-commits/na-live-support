<script setup lang="ts">
// Doc 12 SEC-02 / EC-13 — the webhook destinations: the list an admin keeps of the addresses that rules may call.
// The rows are the frozen B9-S13 M05 (name · address · state with the last delivery · the amber auto-disabled row with
// its last error, the rules that wait for it and Re-enable); the secret that is shown once is the frozen B7-S07 G04.
// Adding, testing, a new secret, pausing and removing have no frame of their own: they use the dialogs and buttons of
// the Workflow pages. Reached from the rules list and from the "Webhook out" card; the seven Workflow rows stay seven.
import { router } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import WebhookDeliveryLog from '../../Components/Workflow/WebhookDeliveryLog.vue';
import WorkflowRefusal from '../../Components/Workflow/WorkflowRefusal.vue';
import WorkflowShell from '../../Components/Workflow/WorkflowShell.vue';
import { post, tr, type Problem } from '../../Components/Workflow/workflowApi';

type Destination = {
    id: string;
    name: string;
    url: string;
    state: 'active' | 'paused' | 'auto_disabled';
    last_error: string | null;
    last_failed_at: string | null;
    last_delivered_at: string | null;
    own_secret: boolean;
    old_secret_until: string | null;
    allowed_out: boolean | null;
    rules: { id: string; name: string; active: boolean }[];
};
const props = defineProps<{
    copy: Record<string, unknown>;
    can: Record<string, boolean>;
    destinations: Destination[];
    limits: { attempts: number; overlap_hours: number; name: number; url: number };
    headers: { signature: string; previous: string; timestamp: string; nonce: string };
    timezone: string;
}>();
// eslint-disable-next-line @typescript-eslint/no-explicit-any
const c = props.copy as any;
const w = c.webhooks;
const DOOR = '/admin/workflow/webhook-destinations';
const readonly = ref(window.innerWidth < 1024); // as the other Workflow lists: read on a phone, change on a larger screen
const canEdit = computed(() => props.can['settings.edit'] === true && !readonly.value);

// A secret that still waits to be stored is never pushed away by the next one.
const canMint = computed(() => canEdit.value && !shown.value);

const adding = ref(false);
const form = ref({ name: '', url: '' });
const formRefusal = ref<{ name?: string; url?: string }>({});
const busy = ref(false);
const said = ref('');
const refusal = ref('');
const renaming = ref<{ id: string; name: string } | null>(null);
const asking = ref<{ kind: 'rotate' | 'remove'; destination: Destination } | null>(null);
const dialog = ref<HTMLElement | null>(null);
const shown = ref<{ name: string; secret: string; rotated: boolean } | null>(null);
const shownBox = ref<HTMLElement | null>(null);
const stored = ref(false);
const copied = ref<'' | 'yes' | 'no'>('');
const logOf = ref<string | null>(null);
const logs = ref<{ refresh: () => Promise<void> }[]>([]);
let opener: HTMLElement | null = null;

const summary = computed(() =>
    tr(w.summary, {
        n: props.destinations.length,
        active: props.destinations.filter((d) => d.state === 'active').length,
    }),
);
const crumb = computed(() => [
    { label: c.nav.backoffice },
    { label: c.nav.workflow, href: '/admin/workflow' },
    { label: c.nav.automation, href: '/admin/workflow/rules' },
    { label: w.title },
]);

/** A database time, on the clock of the company. */
function when(iso: string | null): string {
    if (!iso) return '—';
    const date = new Date(
        iso
            .replace(' ', 'T')
            .replace(/(\.\d{3})\d+/, '$1')
            .replace(/([+-]\d{2})$/, '$1:00'),
    );
    return Number.isNaN(date.getTime())
        ? iso
        : date.toLocaleString(document.documentElement.lang || undefined, {
              timeZone: props.timezone,
              day: 'numeric',
              month: 'short',
              hour: '2-digit',
              minute: '2-digit',
          });
}
function why(word: string): string {
    return word.startsWith('http_') ? tr(w.why.http, { code: word.slice(5) }) : w.why[word];
}
function ruleList(d: Destination): string {
    return d.rules
        .map((r) => (r.active ? `“${r.name}”` : tr(w.rule_off, { name: `“${r.name}”` })))
        .join(', ');
}
/** The door names a field and a reason; the last reason is the finest one. */
function refusedAt(problem: Problem | null, field: string): string | undefined {
    const reason = problem?.errors?.[field]?.at(-1);
    const text = reason ? w.refused[`${field}_${reason}`] : undefined;
    return text ? tr(text, { name: props.limits.name, url: props.limits.url }) : undefined;
}
function refresh(): void {
    router.reload({ only: ['destinations'] });
}
function clear(): void {
    said.value = '';
    refusal.value = '';
}

async function add(): Promise<void> {
    if (busy.value) return;
    clear();
    formRefusal.value = {};
    busy.value = true;
    const result = await post<{ secret: string }>(DOOR, { ...form.value });
    busy.value = false;
    if (!result.ok) {
        formRefusal.value = {
            name: refusedAt(result.problem, 'name'),
            url: refusedAt(result.problem, 'url'),
        };
        if (!formRefusal.value.name && !formRefusal.value.url)
            refusal.value = tr(c.common.refused, { detail: result.refusal });
        return;
    }
    await show({ name: form.value.name.trim(), secret: result.data.secret, rotated: false });
    adding.value = false;
    form.value = { name: '', url: '' };
    refresh();
}
async function show(what: { name: string; secret: string; rotated: boolean }): Promise<void> {
    shown.value = what;
    stored.value = false;
    copied.value = '';
    await nextTick();
    shownBox.value?.focus();
}
function hideSecret(): void {
    shown.value = null;
}
async function copySecret(): Promise<void> {
    try {
        await navigator.clipboard.writeText(shown.value?.secret ?? '');
        copied.value = 'yes';
    } catch {
        copied.value = 'no';
    }
}
async function change(
    d: Destination,
    body: Record<string, unknown>,
    done: string,
): Promise<boolean> {
    if (busy.value) return false;
    clear();
    busy.value = true;
    const result = await post(`${DOOR}/${d.id}`, body);
    busy.value = false;
    if (!result.ok) {
        refusal.value =
            refusedAt(result.problem, 'name') ?? tr(c.common.refused, { detail: result.refusal });
        return false;
    }
    said.value = tr(done, { name: d.name });
    refresh();
    return true;
}
async function rename(d: Destination): Promise<void> {
    if (renaming.value && (await change(d, { name: renaming.value.name }, w.renamed_done)))
        renaming.value = null;
}
async function test(d: Destination): Promise<void> {
    if (busy.value) return;
    clear();
    busy.value = true;
    const result = await post(`${DOOR}/${d.id}/test`, {});
    busy.value = false;
    if (!result.ok) {
        refusal.value =
            refusedAt(result.problem, 'test') ?? tr(c.common.refused, { detail: result.refusal });
        return;
    }
    said.value = tr(w.test_sent, { name: d.name });
    if (logOf.value === d.id) await logs.value[0]?.refresh();
    else logOf.value = d.id;
}
async function ask(kind: 'rotate' | 'remove', destination: Destination, e: Event): Promise<void> {
    clear();
    opener = e.currentTarget as HTMLElement;
    asking.value = { kind, destination };
    await nextTick();
    dialog.value?.focus();
}
function closeDialog(): void {
    asking.value = null;
    opener?.focus();
}
async function confirm(): Promise<void> {
    if (!asking.value || busy.value) return;
    const { kind, destination } = asking.value;
    busy.value = true;
    const result = await post<{ secret?: string }>(
        `${DOOR}/${destination.id}/${kind === 'rotate' ? 'secret/rotate' : 'remove'}`,
        {},
    );
    busy.value = false;
    asking.value = null;
    if (!result.ok) {
        refusal.value = tr(c.common.refused, { detail: result.refusal });
        return;
    }
    if (kind === 'rotate') {
        await show({ name: destination.name, secret: result.data.secret ?? '', rotated: true });
    } else {
        said.value = tr(w.removed_done, { name: destination.name });
        if (logOf.value === destination.id) logOf.value = null;
    }
    refresh();
}
</script>

<template>
    <WorkflowShell
        :copy="c"
        active="rules"
        :title="w.title"
        :summary="summary"
        :crumb="crumb"
        :read-note="readonly ? w.readnote : undefined"
    >
        <template #actions>
            <button
                v-if="canMint && !adding"
                type="button"
                class="bo-btn p"
                data-testid="wf-webhook-new"
                @click="adding = true"
            >
                {{ w.add }}
            </button>
        </template>

        <p class="wh-intro">{{ w.intro }}</p>
        <p v-if="!can['settings.edit']" class="wh-note" data-testid="wf-webhook-viewer">
            {{ w.viewer_note }}
        </p>

        <section
            v-if="shown"
            ref="shownBox"
            class="bo-card wh-secret"
            tabindex="-1"
            data-testid="wf-webhook-secret"
            :aria-label="tr(w.secret_title, { name: shown.name })"
        >
            <h3>{{ tr(w.secret_title, { name: shown.name }) }}</h3>
            <p class="bo-warnbox">
                <b>{{ w.secret_once }}</b> {{ w.secret_note }}
                <template v-if="shown.rotated">{{
                    tr(w.secret_overlap, { hours: limits.overlap_hours })
                }}</template>
            </p>
            <code
                class="wh-code"
                data-testid="wf-webhook-secret-value"
                :aria-label="w.secret_label"
                >{{ shown.secret }}</code
            >
            <div class="wh-line">
                <button
                    type="button"
                    class="bo-btn"
                    data-testid="wf-webhook-secret-copy"
                    @click="copySecret"
                >
                    {{ copied === 'yes' ? w.copied : w.copy }}
                </button>
                <span v-if="copied" role="status" class="bo-hint">{{
                    copied === 'yes' ? w.copied : w.copy_failed
                }}</span>
            </div>
            <label class="wh-line"
                ><input v-model="stored" type="checkbox" data-testid="wf-webhook-secret-stored" />
                {{ w.secret_stored }}</label
            >
            <div>
                <button
                    type="button"
                    class="bo-btn p"
                    :disabled="!stored"
                    data-testid="wf-webhook-secret-done"
                    @click="hideSecret"
                >
                    {{ w.done }}
                </button>
            </div>
        </section>

        <form
            v-if="adding && canEdit"
            class="bo-card wh-form"
            data-testid="wf-webhook-form"
            novalidate
            @submit.prevent="add"
        >
            <div class="bo-fld">
                <label for="wh-name">{{ w.name }}</label>
                <input
                    id="wh-name"
                    v-model="form.name"
                    class="bo-in"
                    :class="{ bad: formRefusal.name }"
                    :maxlength="limits.name"
                    :aria-invalid="!!formRefusal.name"
                    aria-describedby="wh-name-hint"
                    data-testid="wf-webhook-name"
                />
                <p id="wh-name-hint" class="bo-hint" :class="{ 'wh-bad': formRefusal.name }">
                    {{ formRefusal.name ?? w.name_hint }}
                </p>
            </div>
            <div class="bo-fld">
                <label for="wh-url">{{ w.url }}</label>
                <input
                    id="wh-url"
                    v-model="form.url"
                    type="url"
                    dir="ltr"
                    autocomplete="off"
                    spellcheck="false"
                    class="bo-in bo-mono"
                    :class="{ bad: formRefusal.url }"
                    :aria-invalid="!!formRefusal.url"
                    aria-describedby="wh-url-hint"
                    data-testid="wf-webhook-url"
                />
                <p
                    id="wh-url-hint"
                    class="bo-hint"
                    :class="{ 'wh-bad': formRefusal.url }"
                    data-testid="wf-webhook-url-hint"
                >
                    {{ formRefusal.url ?? w.url_hint }}
                </p>
            </div>
            <div class="wh-line">
                <button type="submit" class="bo-btn p" data-testid="wf-webhook-create">
                    {{ w.add_verb }}
                </button>
                <button type="button" class="bo-btn" @click="adding = false">
                    {{ c.common.cancel }}
                </button>
                <span class="bo-hint">{{ w.audited }}</span>
            </div>
        </form>

        <p v-if="said" role="status" class="wh-note" data-testid="wf-webhook-said">{{ said }}</p>
        <WorkflowRefusal :text="refusal" />

        <div v-if="destinations.length === 0" class="bo-card">
            <div class="bo-empty" data-testid="wf-webhook-empty">
                <b>{{ w.empty }}</b>
                <span>{{ w.empty_para }}</span>
            </div>
        </div>

        <template v-for="d in destinations" :key="d.id">
            <section
                class="wh-row"
                :class="{ off: d.state === 'auto_disabled' }"
                :data-destination-row="d.id"
                :aria-label="d.name"
            >
                <div class="wh-main">
                    <form v-if="renaming?.id === d.id" class="wh-line" @submit.prevent="rename(d)">
                        <input
                            v-model="renaming.name"
                            class="bo-in wh-rename"
                            :maxlength="limits.name"
                            :aria-label="w.name"
                            data-testid="wf-webhook-rename-input"
                        />
                        <button
                            type="submit"
                            class="bo-btn sm p"
                            data-testid="wf-webhook-rename-save"
                        >
                            {{ c.common.save }}
                        </button>
                        <button type="button" class="bo-btn sm" @click="renaming = null">
                            {{ c.common.cancel }}
                        </button>
                    </form>
                    <b v-else>{{ d.name }}</b>
                    <div class="u" dir="ltr">{{ d.url }}</div>
                    <p
                        v-if="d.state === 'auto_disabled'"
                        class="amber"
                        data-testid="wf-webhook-auto-disabled"
                    >
                        <b>{{ tr(w.auto_disabled_title, { n: limits.attempts }) }}</b> —
                        {{ w.auto_disabled_body }}
                    </p>
                    <p v-if="d.last_error" :class="d.state === 'auto_disabled' ? 'amber' : 'line'">
                        {{
                            tr(w.last_error, {
                                why: why(d.last_error),
                                when: when(d.last_failed_at),
                            })
                        }}
                    </p>
                    <p class="line" data-testid="wf-webhook-used">
                        <template v-if="d.rules.length">
                            {{ tr(w.used_by, { list: ruleList(d) }) }}
                            <template v-if="d.state !== 'active'">{{ w.used_waits }}</template>
                        </template>
                        <template v-else>{{ w.unused }}</template>
                    </p>
                    <p
                        v-if="d.allowed_out === false"
                        class="amber"
                        data-testid="wf-webhook-not-out"
                    >
                        ⚠ {{ w.not_allowed_out }}
                    </p>
                    <p v-if="!d.own_secret" class="line">{{ w.no_own_secret }}</p>
                    <p v-if="d.old_secret_until" class="line" data-testid="wf-webhook-old-secret">
                        {{ tr(w.old_secret, { when: when(d.old_secret_until) }) }}
                    </p>
                </div>
                <div class="wh-state" :class="d.state" :data-testid="`wf-webhook-state-${d.id}`">
                    <span aria-hidden="true">{{
                        d.state === 'active' ? '●' : d.state === 'paused' ? '⏸' : '⚠'
                    }}</span>
                    {{ w[`state_${d.state}`] }}
                    <small>{{
                        d.last_delivered_at
                            ? tr(w.last_delivery, { when: when(d.last_delivered_at) })
                            : w.no_delivery
                    }}</small>
                </div>
                <div class="wh-acts">
                    <template v-if="canEdit">
                        <button
                            v-if="d.state !== 'active'"
                            type="button"
                            class="bo-btn sm"
                            data-testid="wf-webhook-resume"
                            @click="change(d, { active: true }, w.resumed_done)"
                        >
                            {{ d.state === 'auto_disabled' ? w.reenable : w.resume }}
                        </button>
                        <button
                            type="button"
                            class="bo-btn sm"
                            data-testid="wf-webhook-test"
                            @click="test(d)"
                        >
                            {{ w.test }}
                        </button>
                        <button
                            v-if="d.state === 'active'"
                            type="button"
                            class="bo-btn sm"
                            data-testid="wf-webhook-pause"
                            @click="change(d, { active: false }, w.paused_done)"
                        >
                            {{ w.pause }}
                        </button>
                        <button
                            type="button"
                            class="bo-btn sm"
                            data-testid="wf-webhook-rename"
                            @click="renaming = { id: d.id, name: d.name }"
                        >
                            {{ w.rename }}
                        </button>
                        <button
                            v-if="canMint"
                            type="button"
                            class="bo-btn sm"
                            data-testid="wf-webhook-rotate"
                            @click="ask('rotate', d, $event)"
                        >
                            {{ w.rotate }}
                        </button>
                        <button
                            type="button"
                            class="bo-btn sm"
                            data-testid="wf-webhook-remove"
                            @click="ask('remove', d, $event)"
                        >
                            {{ w.remove }}
                        </button>
                    </template>
                    <button
                        type="button"
                        class="bo-btn sm"
                        :aria-expanded="logOf === d.id"
                        data-testid="wf-webhook-deliveries"
                        @click="logOf = logOf === d.id ? null : d.id"
                    >
                        {{ logOf === d.id ? w.hide_deliveries : w.deliveries }}
                    </button>
                </div>
            </section>
            <WebhookDeliveryLog
                v-if="logOf === d.id"
                ref="logs"
                :copy="c"
                :destination="d"
                :max-attempts="limits.attempts"
                :when="when"
                :why="why"
            />
        </template>

        <section class="bo-card wh-check" data-testid="wf-webhook-check">
            <h3>{{ w.check_title }}</h3>
            <dl>
                <dt class="bo-mono">{{ headers.signature }}</dt>
                <dd>
                    {{
                        tr(w.check_signature, {
                            formula: `${headers.timestamp} . ${headers.nonce} . body`,
                        })
                    }}
                </dd>
                <dt class="bo-mono">{{ headers.previous }}</dt>
                <dd>{{ tr(w.check_previous, { hours: limits.overlap_hours }) }}</dd>
                <dt class="bo-mono">{{ headers.timestamp }}</dt>
                <dd>{{ w.check_timestamp }}</dd>
                <dt class="bo-mono">{{ headers.nonce }}</dt>
                <dd>{{ w.check_nonce }}</dd>
            </dl>
            <p>{{ tr(w.check_retry, { n: limits.attempts }) }}</p>
        </section>

        <div v-if="asking" class="bo-scrim" @click.self="closeDialog">
            <div
                ref="dialog"
                class="bo-dlg"
                role="dialog"
                aria-modal="true"
                aria-labelledby="wh-dialog-title"
                tabindex="-1"
                data-testid="wf-webhook-dialog"
                @keydown.esc="closeDialog"
            >
                <h3 id="wh-dialog-title" class="dt">
                    {{
                        tr(asking.kind === 'rotate' ? w.rotate_title : w.remove_title, {
                            name: asking.destination.name,
                        })
                    }}
                </h3>
                <div class="db">
                    <dl v-if="asking.kind === 'rotate'" class="bo-row2">
                        <dt>{{ w.rotate_now }}</dt>
                        <dd>{{ w.rotate_now_body }}</dd>
                        <dt>{{ w.rotate_old }}</dt>
                        <dd>
                            {{ tr(w.rotate_old_body, { hours: limits.overlap_hours }) }}
                            <template v-if="asking.destination.old_secret_until">{{
                                w.rotate_older
                            }}</template>
                        </dd>
                    </dl>
                    <dl v-else class="bo-row2">
                        <dt>{{ w.remove_rules }}</dt>
                        <dd data-testid="wf-webhook-remove-rules">
                            {{
                                asking.destination.rules.length
                                    ? tr(w.remove_rules_body, {
                                          list: ruleList(asking.destination),
                                      })
                                    : w.remove_rules_none
                            }}
                        </dd>
                        <dt>{{ w.remove_waiting }}</dt>
                        <dd>{{ w.remove_waiting_body }}</dd>
                        <dt>{{ w.remove_back }}</dt>
                        <dd>{{ w.remove_back_body }}</dd>
                    </dl>
                    <p class="bo-hint">{{ w.audited }}</p>
                </div>
                <div class="df">
                    <button type="button" class="bo-btn" @click="closeDialog">
                        {{ c.common.cancel }}
                    </button>
                    <button
                        type="button"
                        class="bo-btn"
                        :class="asking.kind === 'remove' ? 'danger' : 'p'"
                        data-testid="wf-webhook-confirm"
                        @click="confirm"
                    >
                        {{ asking.kind === 'remove' ? w.remove_verb : w.rotate_verb }}
                    </button>
                </div>
            </div>
        </div>
    </WorkflowShell>
</template>

<style>
.wh-intro,
.wh-note {
    margin: 0;
    font-size: 12.5px;
    color: var(--ds-text-secondary);
    max-width: 78ch;
}
.wh-note {
    color: var(--ds-text-primary);
}
.wh-line {
    display: flex;
    gap: 8px;
    align-items: center;
    flex-wrap: wrap;
}
.wh-form,
.wh-secret,
.wh-check {
    padding: 14px 16px;
    display: grid;
    gap: 12px;
}
.wh-form {
    max-width: 640px;
}
.wh-secret {
    max-width: 720px;
}
.wh-secret:focus-visible,
.bo-dlg:focus-visible {
    outline: 2px solid var(--ds-focus-ring);
}
.wh-secret h3,
.wh-check h3 {
    margin: 0;
    font-size: 14px;
    font-weight: 600;
}
.wh-secret p,
.wh-check p {
    margin: 0;
}
.wh-code {
    display: block;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12.5px;
    line-height: 1.6;
    padding: 12px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 6px;
    background: var(--ds-inset-bg);
    color: var(--ds-text-primary);
    word-break: break-all;
    user-select: all;
}
.wh-bad {
    color: var(--ds-danger-text);
}
/* B9-S13 M05 */
.wh-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 150px minmax(140px, 300px);
    gap: 10px;
    align-items: start;
    padding: 10px 12px;
    border: 1px solid var(--ds-border);
    border-radius: 8px;
    background: var(--ds-panel-bg);
    font-size: 12px;
}
.wh-row.off {
    border-color: var(--ds-warn-border);
    background: var(--ds-warn-bg);
}
.wh-row .u {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
    color: var(--ds-text-secondary);
    overflow-wrap: anywhere;
    text-align: start;
}
.wh-row p {
    margin: 4px 0 0;
    font-size: 11px;
    line-height: 1.5;
}
.wh-row .line {
    color: var(--ds-text-secondary);
}
.wh-row .amber {
    color: var(--ds-warn-text);
}
.wh-rename {
    width: auto;
    min-width: 220px;
}
.wh-state {
    font-size: 11.5px;
    font-weight: 600;
}
.wh-state.active {
    color: var(--ds-success-text);
}
.wh-state.paused {
    color: var(--ds-text-secondary);
}
.wh-state.auto_disabled {
    color: var(--ds-warn-text);
}
.wh-state small {
    display: block;
    font-weight: 400;
    font-size: 11px;
    color: var(--ds-text-secondary);
}
.wh-acts {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    justify-content: flex-end;
}
.wh-check {
    font-size: 12px;
    color: var(--ds-text-secondary);
}
.wh-check dl {
    display: grid;
    grid-template-columns: max-content minmax(0, 1fr);
    gap: 6px 14px;
    margin: 0;
}
.wh-check dt {
    color: var(--ds-text-primary);
}
.wh-check dd {
    margin: 0;
}
@media (max-width: 767px) {
    .wh-row,
    .wh-check dl {
        grid-template-columns: minmax(0, 1fr);
    }
    .wh-acts {
        justify-content: flex-start;
    }
}
</style>
