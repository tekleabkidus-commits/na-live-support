<script setup lang="ts">
// B6-S16 P01 to P04: every stop on one page, for somebody who is alone at two in the morning with
// a phone in one hand. What will happen stands above the button. Pressing asks once more, on the
// whole screen of a phone; starting again needs one press only. The page reads itself afterwards:
// what is stopped, by whom, since when, and what waits.
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AskDialog from '@/Components/Settings/AskDialog.vue';
import SettingsShell, { type MenuRow } from '@/Components/Settings/SettingsShell.vue';
import { ask, choice, text, useFresh, type Texts } from '@/Components/Settings/screens';

interface Control {
    id: string;
    area: string;
    may: boolean;
    stopped: boolean;
    name: string;
    title: string;
    body: string;
    figure: string;
    stop: string;
    resume: string;
    confirm: string;
    yes: string;
    costs: string[];
    kept: string;
    since: string | null;
    by: string | null;
    why: string | null;
    effect: string | null;
    partial: string | null;
    module_off: string | null;
}
interface Confirm {
    title: string;
    lead: string | null;
    also: { title: string; body: string } | null;
    lines: string[];
    kept: string;
    typed: boolean;
    confirmed: string[];
    action: string;
}
interface Channel {
    key: string;
    name: string;
    on: boolean;
    may: boolean;
    figure: string;
    since: string | null;
    by: string | null;
    why: string | null;
    waiting: string | null;
    /** Null for somebody who cannot move it, or while the switches are away. */
    confirm: Confirm | null;
}
const props = defineProps<{
    copy: Texts;
    confirmCopy: Texts;
    shell: Texts;
    can: Record<string, boolean>;
    menu: MenuRow[];
    page: {
        controls: Control[];
        channels: Channel[];
        modules: Channel[];
        stopped: number;
        log: { at: string; what: string; why: string | null; who: string }[];
    };
}>();
const t = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, path, vars);
const c = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.confirmCopy, path, vars);

const running = computed(() => props.page.controls.filter((x) => !x.stopped));
const stopped = computed(() => props.page.controls.filter((x) => x.stopped));
const channelsOff = computed(() => props.page.channels.filter((x) => !x.on));

const control = ref<Control | null>(null);
const channel = ref<Channel | null>(null);
const lists = computed(() => [
    { key: 'channels', rows: props.page.channels },
    { key: 'modules', rows: props.page.modules },
]);
useFresh(['page'], 15, () => control.value !== null || channel.value !== null);
const busy = ref('');
const problem = ref('');

const URLS: Record<string, string> = {
    chatbot: '/admin/settings/stops/ai/chatbot',
    copilot: '/admin/settings/stops/ai/copilot',
    rules: '/admin/settings/flags/automation.rules_pause',
    sends: '/admin/settings/stops/sends',
};
async function move(x: Control, stop: boolean, reason = ''): Promise<void> {
    busy.value = x.id;
    problem.value = '';
    const body =
        x.id === 'rules'
            ? { on: stop, reason: reason || null, confirmed: [] }
            : { stopped: stop, reason: reason || null };
    const r = await ask(props.shell, 'POST', URLS[x.id] ?? '', body);
    busy.value = '';
    if (!r.ok) {
        problem.value = `${t(stop ? 'failed' : 'failed_resume')} ${r.problem}`;
        if (control.value) return;
    }
    control.value = null;
    router.reload({ only: ['page', 'backoffice_nav'] });
}
async function flip(x: Channel, given: { typed: string; reason: string }): Promise<void> {
    busy.value = x.key;
    problem.value = '';
    const r = await ask(props.shell, 'POST', '/admin/settings/flags/' + x.key, {
        on: !x.on,
        reason: given.reason || null,
        confirmed: x.confirm?.confirmed ?? [],
        typed: given.typed || null,
    });
    busy.value = '';
    const again = r.json.confirm as Confirm | null | undefined;
    if (!r.ok && again) {
        channel.value = { ...x, confirm: again };
        problem.value = r.problem;
        return;
    }
    if (!r.ok) problem.value = `${t(x.on ? 'failed' : 'failed_resume')} ${r.problem}`;
    if (r.ok || !channel.value) {
        channel.value = null;
        router.reload({ only: ['page', 'backoffice_nav'] });
    }
}
/** Starting again is one press, unless it would bring other modules with it. */
function resume(x: Channel): void {
    if (x.confirm?.confirmed.length) channel.value = x;
    else void flip(x, { typed: '', reason: '' });
}
</script>

<template>
    <SettingsShell
        :shell="shell"
        :menu="menu"
        active="flags"
        :title="t('title')"
        :sub="t('sub')"
        chip="features.toggle"
        phone
        full
    >
        <template #actions>
            <span
                class="set-chip"
                :class="page.stopped ? 'bad' : 'ok'"
                role="status"
                data-testid="stops-state"
            >
                <span aria-hidden="true">{{ page.stopped ? '◼' : '●' }}</span>
                {{ page.stopped ? choice(t('some'), page.stopped) : t('none') }}
            </span>
        </template>
        <p
            v-if="problem && !control && !channel"
            class="set-bad"
            role="alert"
            data-testid="stops-problem"
        >
            {{ problem }}
        </p>

        <section v-if="page.stopped" class="now" data-testid="stops-now">
            <h2>{{ t('now_title') }}</h2>
            <article
                v-for="x in stopped"
                :key="x.id"
                class="set-card pad halt"
                :data-testid="'stopped-' + x.id"
            >
                <div>
                    <b>{{ x.since ?? x.name }}</b>
                    <p>{{ x.by }} {{ x.effect }}</p>
                    <p v-if="x.why">{{ x.why }}</p>
                </div>
                <button
                    type="button"
                    class="set-btn stopb"
                    :disabled="!x.may || busy === x.id"
                    :data-testid="'resume-' + x.id"
                    @click="move(x, false)"
                >
                    {{ x.resume }}
                </button>
            </article>
            <article
                v-for="x in channelsOff"
                :key="x.key"
                class="set-card pad halt"
                :data-testid="'stopped-' + x.key"
            >
                <div>
                    <b>{{ x.since ?? x.name }}</b>
                    <p>{{ x.by }} {{ x.waiting }}</p>
                    <p v-if="x.why">{{ x.why }}</p>
                </div>
                <button
                    type="button"
                    class="set-btn stopb"
                    :disabled="!x.may || busy === x.key"
                    :data-testid="'resume-' + x.key"
                    @click="resume(x)"
                >
                    {{ t('channel_start') }}
                </button>
            </article>
        </section>

        <section class="stops">
            <article
                v-for="x in running"
                :key="x.id"
                class="set-card pad stop"
                :data-testid="'control-' + x.id"
            >
                <p class="set-muted">{{ x.area }}</p>
                <h2>{{ x.title }}</h2>
                <p>{{ x.body }}</p>
                <p class="set-muted">{{ x.module_off ?? x.figure }}</p>
                <p v-if="x.partial" class="set-muted">{{ x.partial }}</p>
                <button
                    type="button"
                    class="set-btn danger stopb"
                    :disabled="!x.may || x.module_off !== null"
                    :data-testid="'stop-' + x.id"
                    @click="((problem = ''), (control = x))"
                >
                    <span aria-hidden="true">◼</span> {{ x.stop }}
                </button>
                <p v-if="!x.may" class="set-muted">🔒 {{ t('needs_permission') }}</p>
            </article>
        </section>

        <section
            v-for="list in lists"
            :key="list.key"
            class="set-card pad chans"
            :data-testid="'stops-' + list.key"
        >
            <div class="chans-h">
                <h2>{{ t(list.key) }}</h2>
                <span class="set-muted">{{ t(list.key + '_note') }}</span>
                <a v-if="list.key === 'channels'" class="set-link" href="/admin/settings/flags">{{
                    t('all_flags')
                }}</a>
            </div>
            <div v-for="x in list.rows" :key="x.key" class="chan" :data-testid="'channel-' + x.key">
                <span
                    ><b>{{ x.name }}</b>
                    <span class="set-chip" :class="x.on ? 'ok' : 'bad'">{{
                        x.on ? t('on') : t('off')
                    }}</span
                    ><br /><span class="set-muted">{{ x.figure }}</span></span
                >
                <button
                    v-if="x.on"
                    type="button"
                    class="set-btn stopb"
                    :disabled="!x.may"
                    :data-testid="'stop-' + x.key"
                    :aria-label="t('channel_stop') + ': ' + x.name"
                    @click="((problem = ''), (channel = x))"
                >
                    {{ t('channel_stop') }}
                </button>
                <button
                    v-else-if="list.key === 'modules'"
                    type="button"
                    class="set-btn"
                    :disabled="!x.may || busy === x.key"
                    :data-testid="'resume-' + x.key"
                    :aria-label="t('channel_start') + ': ' + x.name"
                    @click="resume(x)"
                >
                    {{ t('channel_start') }}
                </button>
            </div>
        </section>

        <div class="set-note">
            <span
                ><b>{{ t('promise_title') }}</b
                ><br />{{ t('promise_body') }}</span
            >
        </div>

        <section class="set-card pad" data-testid="stops-log">
            <h2>{{ t('log_title') }}</h2>
            <p v-if="!page.log.length" class="set-muted">{{ t('log_empty') }}</p>
            <table v-else class="log">
                <thead>
                    <tr>
                        <th scope="col">{{ t('log_when') }}</th>
                        <th scope="col">{{ t('log_what') }}</th>
                        <th scope="col">{{ t('log_who') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(row, i) in page.log" :key="i">
                        <td>{{ row.at }}</td>
                        <td>
                            {{ row.what }}<template v-if="row.why">: “{{ row.why }}”</template>
                        </td>
                        <td>{{ row.who }}</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <AskDialog
            v-if="control"
            :title="control.stop + '?'"
            :yes="control.yes"
            :no="t('cancel')"
            danger
            full
            :busy="busy !== ''"
            :problem="problem"
            :reason-label="t('reason_label')"
            testid="stop-confirm"
            @no="control = null"
            @yes="move(control, true, $event.reason)"
        >
            <p>{{ control.confirm }}</p>
            <ul class="ask-lines">
                <li><span aria-hidden="true">✓</span> {{ control.kept }}</li>
                <li v-for="(cost, i) in control.costs" :key="i">
                    <span aria-hidden="true">!</span> {{ cost }}
                </li>
                <li><span aria-hidden="true">↺</span> {{ t('undo') }}</li>
            </ul>
            <p class="set-muted">{{ t('recorded') }}</p>
        </AskDialog>
        <AskDialog
            v-if="channel && channel.confirm"
            :key="channel.key + channel.confirm.confirmed.join()"
            :title="channel.confirm.title"
            :yes="channel.confirm.action"
            :no="t('cancel')"
            :danger="channel.on"
            full
            :busy="busy !== ''"
            :problem="problem"
            :word="channel.confirm.typed ? 'CLOSE ALL' : null"
            :word-label="c('last_type')"
            :reason-label="t('reason_label')"
            testid="channel-confirm"
            @no="channel = null"
            @yes="flip(channel, $event)"
        >
            <p v-if="channel.confirm.lead" class="set-bad">
                <b>{{ channel.confirm.lead }}</b>
            </p>
            <div v-if="channel.confirm.also" class="set-note warn">
                <span
                    ><b>{{ channel.confirm.also.title }}</b
                    ><br />{{ channel.confirm.also.body }}</span
                >
            </div>
            <ul class="dots">
                <li v-for="(line, i) in channel.confirm.lines" :key="i">{{ line }}</li>
            </ul>
            <p>{{ channel.confirm.kept }}</p>
            <p class="set-muted">{{ t('recorded') }}</p>
        </AskDialog>
    </SettingsShell>
</template>

<style scoped>
.now {
    display: grid;
    gap: 10px;
}
.halt {
    display: flex;
    gap: 14px;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    border-color: var(--ds-danger-border);
    background: var(--ds-danger-bg);
}
.halt p {
    margin: 2px 0 0;
}
.stops {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
    gap: 12px;
}
.stop {
    display: grid;
    gap: 8px;
    align-content: start;
}
.stop p {
    margin: 0;
}
.stop h2 {
    font-size: 15px;
}
.stop .stopb {
    margin-block-start: 4px;
    min-height: 44px;
}
.chans {
    display: grid;
    gap: 4px;
}
.chans-h {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    align-items: baseline;
}
.chans-h .set-link {
    margin-inline-start: auto;
}
.chan {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    padding: 10px 0;
    border-block-start: 1px solid var(--ds-border-soft);
}
.log {
    width: 100%;
    border-collapse: collapse;
    margin-block-start: 8px;
}
.log th {
    text-align: start;
    font-size: 11.5px;
    color: var(--ds-text-muted);
    font-weight: 600;
}
.log th,
.log td {
    padding: 7px 10px 7px 0;
    border-block-end: 1px solid var(--ds-border-soft);
    vertical-align: top;
}
.log td:first-child {
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
@media (max-width: 767px) {
    .stop .stopb,
    .halt .stopb {
        min-height: 56px;
        width: 100%;
        font-size: 15px;
    }
    .chan .stopb {
        min-height: 56px;
        min-width: 92px;
    }
}
.chan .set-chip {
    margin-inline-start: 6px;
}
</style>
