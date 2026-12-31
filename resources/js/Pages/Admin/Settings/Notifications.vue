<script setup lang="ts">
// B6-S12: which notices reach me, by which way, and who decided it. Every cell is a word: the layer
// that decided is the point of this page, and a sign alone is learned wrong once and then trusted.
// The server says what happens; this page never works it out a second time.
import { computed, reactive, ref } from 'vue';
import SettingsShell, { type MenuRow } from '@/Components/Settings/SettingsShell.vue';
import NoticeTabs from '@/Components/Settings/NoticeTabs.vue';
import { ask, choice, text, useWide, type Texts } from '@/Components/Settings/screens';

type Channel = 'in_app' | 'email' | 'sms';
interface Cell {
    on: boolean;
    by: 'platform' | 'role' | 'own' | 'mandate' | 'instead';
    open: boolean;
    said: string;
    own: boolean | null;
    mandated: boolean;
    why: { of: string; is: string }[];
    result: string;
}
interface Row {
    family: string;
    label: string;
    cells: Record<Channel, Cell>;
    lock: { channel: Channel; by: string; reason: string; instead: string | null } | null;
}
interface Mine {
    rows: Row[];
    hidden: number;
    sms: 'module' | 'gateway' | 'phone' | 'consent' | null;
    phone: string | null;
    consent: boolean;
    zone: string;
    own_zone: string | null;
    zones: string[];
    muted: string | null;
    keep: number;
}
const props = defineProps<{
    copy: Texts;
    shell: Texts;
    can: Record<string, boolean>;
    menu: MenuRow[];
    person: string;
    mine: Mine;
}>();
const t = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, path, vars);
const CHANNELS: Channel[] = ['in_app', 'email', 'sms'];
const wide = useWide();

const me = ref<Mine>(props.mine);
const busy = reactive<Record<string, boolean>>({});
const open = ref('');
const said = ref('');
const failed = ref<{ family: string; channel: Channel; on: boolean | null; text: string } | null>(
    null,
);
const at = (r: Row, c: Channel): string => `${r.family}.${c}`;
const sign = (c: Cell): string =>
    c.by === 'mandate' || c.by === 'instead'
        ? '🔒'
        : !c.open
          ? '–'
          : c.by !== 'own'
            ? '◐'
            : c.on
              ? '●'
              : '○';
const name = (c: Channel): string => t('channel.' + c);
/** A locked way cannot be pressed, and neither can one that reaches nobody. */
const fixed = (c: Cell): boolean => c.mandated || !c.open || c.by === 'instead';

async function choose(row: Row, channel: Channel, on: boolean | null): Promise<void> {
    const id = at(row, channel);
    busy[id] = true;
    said.value = '';
    const r = await ask(props.shell, 'PUT', '/admin/settings/notifications/mine', {
        family: row.family,
        channel,
        on,
    });
    busy[id] = false;
    if (r.ok) {
        me.value = r.json.mine as Mine;
        said.value = t('save.saved');
        failed.value = null;
        return;
    }
    // K11: the row by its name, and what it is back to.
    failed.value = {
        family: row.family,
        channel,
        on,
        text:
            t('save.failed', {
                what: row.label,
                channel: name(channel),
                state: row.cells[channel].said,
            }) +
            '. ' +
            r.problem,
    };
}
function again(): void {
    const f = failed.value;
    const row = f ? me.value.rows.find((r) => r.family === f.family) : undefined;
    if (f && row) void choose(row, f.channel, f.on);
}

const muting = ref(false);
async function mute(during: '2h' | 'today' | null): Promise<void> {
    muting.value = true;
    const r = await ask(props.shell, 'POST', '/admin/settings/notifications/mute', { for: during });
    muting.value = false;
    problem.value = r.problem;
    if (r.ok) me.value.muted = (r.json.said as string | null) ?? null;
}

const problem = ref('');
const zone = ref(props.mine.own_zone ?? '');
async function saveZone(): Promise<void> {
    const r = await ask(props.shell, 'PUT', '/admin/settings/notifications/zone', {
        zone: zone.value || null,
    });
    problem.value = r.problem;
    if (r.ok) {
        me.value = r.json.mine as Mine;
        said.value = t('save.saved');
    }
}

const editing = ref(false);
const phone = ref('');
const agree = ref(false);
const phoneProblem = ref('');
async function savePhone(number: string | null): Promise<void> {
    const r = await ask(props.shell, 'PUT', '/admin/settings/notifications/phone', {
        phone: number,
        consent: number !== null && agree.value,
    });
    phoneProblem.value = r.problem;
    if (r.ok) {
        me.value = r.json.mine as Mine;
        editing.value = false;
        phone.value = '';
        agree.value = false;
        said.value = t('save.saved');
    }
}
/** The company cannot send SMS at all: then a number here would promise something. */
const smsOff = computed(() => me.value.sms === 'module' || me.value.sms === 'gateway');
</script>

<template>
    <SettingsShell
        :shell="shell"
        :menu="menu"
        active="notifications"
        :title="t('title')"
        :sub="t('lead_mine', { name: person })"
        :narrow-title="t('narrow.title')"
        :narrow-body="t('narrow.body')"
        full
    >
        <NoticeTabs :copy="copy" active="mine" :both="can['settings.view'] === true" />

        <section class="set-card pad nt-mute" data-testid="mute">
            <div>
                <h2>
                    {{ me.muted ? t('mute.until', { time: me.muted }) : t('mute.title') }}
                </h2>
                <p class="set-muted">
                    {{ t('mute.body') }}
                    <template v-if="me.keep">{{ choice(t('mute.keep'), me.keep) }}</template>
                </p>
            </div>
            <div class="set-acts">
                <button
                    v-if="me.muted"
                    type="button"
                    class="set-btn"
                    :disabled="muting"
                    data-testid="mute-end"
                    @click="mute(null)"
                >
                    {{ t('mute.end') }}
                </button>
                <template v-else>
                    <button
                        type="button"
                        class="set-btn"
                        :disabled="muting"
                        data-testid="mute-2h"
                        @click="mute('2h')"
                    >
                        {{ t('mute.two_hours') }}
                    </button>
                    <button
                        type="button"
                        class="set-btn"
                        :disabled="muting"
                        data-testid="mute-today"
                        @click="mute('today')"
                    >
                        {{ t('mute.today') }}
                    </button>
                </template>
            </div>
        </section>

        <p v-if="said" class="set-good" role="status">{{ said }}</p>
        <p v-if="problem" class="set-bad" role="alert">{{ problem }}</p>
        <div v-if="failed" class="set-bad nt-fail" role="alert" data-testid="notice-failed">
            <span
                ><b>{{ failed.text }}</b
                ><br />{{ t('save.others') }}</span
            >
            <button type="button" class="set-btn sm" @click="again">{{ t('save.again') }}</button>
        </div>

        <p v-if="me.sms" class="set-note" data-testid="sms-closed">{{ t('sms.' + me.sms) }}</p>

        <section v-if="me.rows.length === 0" class="set-card pad">
            <h2>{{ t('table.empty') }}</h2>
            <p>{{ t('table.empty_body') }}</p>
        </section>

        <!-- Wide: the grid. Phone: one card for each kind, to read (B6-S12 §C). -->
        <div v-else-if="wide" class="set-card nt-wrap">
            <table class="nt" data-testid="notice-grid">
                <caption class="nt-cap">
                    {{
                        t('table.caption')
                    }}
                </caption>
                <thead>
                    <tr>
                        <th scope="col">{{ t('table.what') }}</th>
                        <th v-for="c in CHANNELS" :key="c" scope="col">{{ name(c) }}</th>
                        <th scope="col">
                            <span class="nt-sr">{{ t('table.why') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody v-for="r in me.rows" :key="r.family" :data-testid="'notice-' + r.family">
                    <tr>
                        <th scope="row">
                            {{ r.label }}
                            <span v-if="r.lock" class="set-chip"
                                >🔒 {{ t('key.locked') }} · {{ name(r.lock.channel) }}</span
                            >
                        </th>
                        <td v-for="c in CHANNELS" :key="c">
                            <span
                                v-if="fixed(r.cells[c])"
                                class="nt-c still"
                                :class="{ yes: r.cells[c].on }"
                                :aria-label="
                                    t('press.fixed', {
                                        what: r.label,
                                        channel: name(c),
                                        state: r.cells[c].said,
                                    })
                                "
                                role="img"
                                :data-testid="`cell-${r.family}-${c}`"
                                ><i aria-hidden="true">{{ sign(r.cells[c]) }}</i
                                >{{ r.cells[c].said }}</span
                            >
                            <button
                                v-else
                                type="button"
                                class="nt-c"
                                :class="{ yes: r.cells[c].on, own: r.cells[c].by === 'own' }"
                                role="switch"
                                :aria-checked="r.cells[c].on"
                                :aria-label="
                                    t('press.fixed', {
                                        what: r.label,
                                        channel: name(c),
                                        state: r.cells[c].said,
                                    })
                                "
                                :disabled="busy[at(r, c)]"
                                :data-testid="`cell-${r.family}-${c}`"
                                @click="choose(r, c, !r.cells[c].on)"
                            >
                                <i aria-hidden="true">{{ sign(r.cells[c]) }}</i
                                >{{ r.cells[c].said }}
                            </button>
                        </td>
                        <td>
                            <button
                                type="button"
                                class="set-link nt-why"
                                :aria-expanded="open === r.family"
                                :aria-controls="'why-' + r.family"
                                :aria-label="t('table.why_of', { what: r.label })"
                                :data-testid="'why-' + r.family + '-open'"
                                @click="open = open === r.family ? '' : r.family"
                            >
                                {{ t('table.why') }}
                            </button>
                        </td>
                    </tr>
                    <tr v-if="open === r.family" :id="'why-' + r.family">
                        <td colspan="5">
                            <div class="nt-reasons">
                                <section v-for="c in CHANNELS" :key="c">
                                    <h3>{{ name(c) }}</h3>
                                    <dl>
                                        <template v-for="w in r.cells[c].why" :key="w.of"
                                            ><dt>{{ w.of }}</dt>
                                            <dd>{{ w.is }}</dd></template
                                        >
                                        <dt>
                                            <b>{{ t('why.result') }}</b>
                                        </dt>
                                        <dd>
                                            <b>{{ r.cells[c].result }}</b>
                                        </dd>
                                    </dl>
                                    <button
                                        v-if="r.cells[c].own !== null"
                                        type="button"
                                        class="set-link"
                                        :data-testid="`back-${r.family}-${c}`"
                                        @click="choose(r, c, null)"
                                    >
                                        {{ t('press.back') }}
                                    </button>
                                </section>
                            </div>
                        </td>
                    </tr>
                    <tr v-if="r.lock && open === r.family">
                        <td colspan="5">
                            <div class="set-note" :data-testid="'lock-' + r.family">
                                <span>
                                    <b>{{ t('lock.title') }}</b
                                    ><br />
                                    “{{ r.lock.reason }}” {{ r.lock.by }}<br />
                                    {{
                                        r.lock.instead
                                            ? t('lock.instead', {
                                                  channel: name(r.lock.channel),
                                                  other: r.lock.instead,
                                              })
                                            : t('lock.keeps', { channel: name(r.lock.channel) })
                                    }}
                                </span>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p class="nt-key">
                <b>{{ t('key.title') }}</b>
                <span><i aria-hidden="true">●</i> {{ t('key.own_on') }}</span>
                <span><i aria-hidden="true">○</i> {{ t('key.own_off') }}</span>
                <span><i aria-hidden="true">◐</i> {{ t('key.follows') }}</span>
                <span><i aria-hidden="true">🔒</i> {{ t('key.locked') }}</span>
                <span><i aria-hidden="true">–</i> {{ t('key.closed') }}</span>
            </p>
        </div>
        <div v-else class="nt-cards" data-testid="notice-cards">
            <article v-for="r in me.rows" :key="r.family" class="set-card pad">
                <h2>{{ r.label }} <span v-if="r.lock" aria-hidden="true">🔒</span></h2>
                <p v-if="r.lock" class="set-muted">
                    {{ r.lock.by }}: “{{ r.lock.reason }}”
                    <template v-if="r.lock.instead">{{
                        t('lock.instead', { channel: name(r.lock.channel), other: r.lock.instead })
                    }}</template>
                </p>
                <dl>
                    <template v-for="c in CHANNELS" :key="c"
                        ><dt>{{ name(c) }}</dt>
                        <dd>
                            <i aria-hidden="true">{{ sign(r.cells[c]) }}</i> {{ r.cells[c].said }}
                        </dd></template
                    >
                </dl>
            </article>
        </div>
        <p v-if="me.hidden" class="set-muted">{{ t('table.hidden', { count: me.hidden }) }}</p>

        <div class="nt-two">
            <section class="set-card pad nt-form" data-testid="phone">
                <h2>{{ t('phone.title') }}</h2>
                <p v-if="smsOff">{{ t('sms.' + me.sms) }}</p>
                <template v-else>
                    <p>{{ me.phone ? t('phone.has', { phone: me.phone }) : t('phone.none') }}</p>
                    <form v-if="editing || !me.phone" @submit.prevent="savePhone(phone)">
                        <label for="nt-phone">{{ t('phone.label') }}</label>
                        <input
                            id="nt-phone"
                            v-model="phone"
                            class="set-in"
                            type="tel"
                            autocomplete="tel"
                            inputmode="tel"
                            dir="ltr"
                            data-testid="phone-number"
                        />
                        <label class="nt-agree"
                            ><input v-model="agree" type="checkbox" data-testid="phone-agree" />
                            <span>{{ t('phone.consent') }}</span></label
                        >
                        <p v-if="phoneProblem" class="set-bad" role="alert">{{ phoneProblem }}</p>
                        <div class="set-acts">
                            <button
                                type="submit"
                                class="set-btn p"
                                :disabled="!phone.trim() || !agree"
                                data-testid="phone-save"
                            >
                                {{ t('phone.save') }}
                            </button>
                        </div>
                    </form>
                    <div v-else class="set-acts">
                        <button type="button" class="set-btn" @click="editing = true">
                            {{ t('phone.change') }}
                        </button>
                        <button
                            type="button"
                            class="set-btn"
                            data-testid="phone-remove"
                            @click="savePhone(null)"
                        >
                            {{ t('phone.remove') }}
                        </button>
                    </div>
                    <p class="set-muted">{{ t('phone.says') }}</p>
                </template>
            </section>
            <section class="set-card pad nt-form">
                <h2>
                    <label for="nt-zone">{{ t('zone.label') }}</label>
                </h2>
                <p class="set-muted">{{ t('zone.body') }}</p>
                <select
                    id="nt-zone"
                    v-model="zone"
                    class="set-in"
                    data-testid="zone"
                    @change="saveZone"
                >
                    <option value="">
                        {{ t('zone.company') }}{{ me.own_zone ? '' : ` (${me.zone})` }}
                    </option>
                    <option v-for="z in me.zones" :key="z" :value="z">{{ z }}</option>
                </select>
            </section>
        </div>
    </SettingsShell>
</template>

<style>
.nt-mute {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    align-items: center;
    justify-content: space-between;
}
.nt-mute p,
.nt-form p {
    margin: 0;
}
.nt-fail {
    display: flex;
    gap: 12px;
    align-items: center;
    justify-content: space-between;
}
.nt-wrap {
    overflow-x: auto;
}
.nt {
    width: 100%;
    border-collapse: collapse;
}
.nt-cap,
.nt-sr {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip-path: inset(50%);
    white-space: nowrap;
}
.nt th,
.nt td {
    padding: 6px 10px;
    border-block-end: 1px solid var(--ds-border-soft);
    text-align: start;
    vertical-align: middle;
}
.nt thead th {
    font-size: 12px;
    color: var(--ds-text-muted);
}
.nt tbody th {
    font-weight: 600;
    min-width: 210px;
}
.nt-c {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    min-height: 44px;
    min-width: 128px;
    padding: 4px 11px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 9px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-secondary);
    font: inherit;
    font-size: 13px;
    text-align: start;
    cursor: pointer;
}
.nt-c i,
.nt-key i,
.nt-cards i {
    font-style: normal;
    width: 1em;
    text-align: center;
}
.nt-c.yes {
    color: var(--ds-text-primary);
    font-weight: 600;
}
.nt-c.own.yes {
    border-color: var(--ds-accent);
}
.nt-c:hover:not(.still):not(:disabled) {
    background: var(--ds-row-hover);
}
.nt-c.still {
    border-color: transparent;
    background: none;
    cursor: default;
}
.nt-why {
    min-height: 44px;
}
.nt-reasons {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
    gap: 18px;
    padding: 6px 0 10px;
}
.nt-reasons h3 {
    margin: 0 0 6px;
    font-size: 13px;
}
.nt-reasons dl,
.nt-cards dl {
    margin: 0 0 6px;
    display: grid;
    grid-template-columns: auto 1fr;
    gap: 4px 12px;
    font-size: 13px;
}
.nt-reasons dt,
.nt-cards dt {
    color: var(--ds-text-secondary);
}
.nt-reasons dd,
.nt-cards dd {
    margin: 0;
}
.nt-key {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 16px;
    margin: 0;
    padding: 12px;
    font-size: 12.5px;
    color: var(--ds-text-secondary);
}
.nt-cards {
    display: grid;
    gap: 10px;
}
.nt-cards h2 {
    margin: 0 0 8px;
    font-size: 15px;
}
.nt-two {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(290px, 1fr));
    gap: 14px;
    align-items: start;
}
.nt-form,
.nt-form form {
    display: grid;
    gap: 10px;
}
.nt-form h2 {
    margin: 0;
}
.nt-form .set-in {
    width: 100%;
}
.nt-agree {
    display: flex;
    gap: 9px;
    align-items: flex-start;
    min-height: 44px;
}
.nt-agree input {
    width: 18px;
    height: 18px;
    margin-block-start: 2px;
    accent-color: var(--ds-accent);
}
</style>
