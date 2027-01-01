<script setup lang="ts">
// B6-S12 K05 to K07: the middle layer. The number before saving leaves out who chose for themselves
// and says so: that is the difference between a number an admin trusts and one they learn not to.
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import SettingsShell, { type MenuRow } from '@/Components/Settings/SettingsShell.vue';
import NoticeTabs from '@/Components/Settings/NoticeTabs.vue';
import AskDialog from '@/Components/Settings/AskDialog.vue';
import PendingList, { type Pending } from '@/Components/Settings/PendingList.vue';
import { ask, choice, text, useWide, type Texts } from '@/Components/Settings/screens';

type Channel = 'in_app' | 'email' | 'sms';
interface Cell {
    platform: boolean;
    role: boolean | null;
    mandated: boolean;
    reason: string | null;
    by: string | null;
    chose: number;
}
interface Row {
    family: string;
    label: string;
    cells: Record<Channel, Cell>;
}
interface Role {
    id: string;
    name: string;
    people: number;
}
interface Shown {
    role: Role;
    rows: Row[];
}
const props = defineProps<{
    copy: Texts;
    words: Texts;
    shell: Texts;
    can: Record<string, boolean>;
    menu: MenuRow[];
    roles: Role[];
    shown: Shown | null;
    pending: Pending[];
}>();
const t = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, path, vars);
const CHANNELS: Channel[] = ['in_app', 'email', 'sms'];
const wide = useWide();
const may = computed(() => props.can['settings.edit'] === true && wide.value);
const at = ref<Shown | null>(props.shown);
watch(
    () => props.shown,
    (now) => (at.value = now),
);
const name = (c: Channel): string => t('channel.' + c);
const state = (on: boolean): string => t(on ? 'why.on' : 'why.off');
const value = (c: Cell): string => (c.role === null ? '' : c.role ? 'on' : 'off');
const word = (v: string, c: Cell): string =>
    v === ''
        ? t('roles.option_standard', { state: state(c.platform) })
        : t(v === 'on' ? 'roles.option_on' : 'roles.option_off');

const asked = ref<{ row: Row; channel: Channel; to: string } | null>(null);
const locking = ref<{ row: Row; channel: Channel; on: boolean } | null>(null);
const busy = ref(false);
const problem = ref('');
const said = ref('');
const cell = computed(() => asked.value?.row.cells[asked.value.channel] ?? null);
const reached = computed(() =>
    Math.max(0, (at.value?.role.people ?? 0) - (cell.value?.chose ?? 0)),
);

function open(row: Row, channel: Channel, e: Event): void {
    const field = e.target as HTMLSelectElement;
    const to = field.value;
    field.value = value(row.cells[channel]); // nothing is changed before somebody said yes
    problem.value = '';
    said.value = '';
    asked.value = { row, channel, to };
}
async function save(): Promise<void> {
    const a = asked.value;
    if (!a || !at.value) return;
    busy.value = true;
    const r = await ask(
        props.shell,
        'PUT',
        `/admin/settings/notifications/roles/${at.value.role.id}`,
        { family: a.row.family, channel: a.channel, on: a.to === '' ? null : a.to === 'on' },
    );
    busy.value = false;
    problem.value = r.problem;
    if (!r.ok) return;
    at.value = r.json.shown as Shown;
    asked.value = null;
    said.value = t('save.saved');
}
async function lock(reason: string): Promise<void> {
    const l = locking.value;
    if (!l || !at.value) return;
    busy.value = true;
    const r = await ask(
        props.shell,
        'POST',
        `/admin/settings/notifications/roles/${at.value.role.id}/mandate`,
        { family: l.row.family, channel: l.channel, mandated: l.on, reason },
    );
    busy.value = false;
    problem.value = r.problem;
    if (!r.ok) return;
    at.value = r.json.shown as Shown;
    locking.value = null;
    said.value = t(r.json.waits ? 'roles.waits' : 'save.saved');
    if (r.json.waits) router.reload({ only: ['pending'] });
}
function go(e: Event): void {
    router.visit('/admin/settings/notifications/roles/' + (e.target as HTMLSelectElement).value, {
        preserveScroll: true,
    });
}
</script>

<template>
    <SettingsShell
        :shell="shell"
        :menu="menu"
        active="notifications"
        :title="t('title')"
        :sub="t('lead_roles')"
        :narrow-title="t('narrow.title')"
        full
    >
        <NoticeTabs :copy="copy" active="roles" both />
        <PendingList
            :pending="pending"
            :words="words"
            :shell="shell"
            base="/admin/settings/changes"
        />
        <p v-if="can['settings.edit'] !== true" class="set-note">{{ t('roles.read_only') }}</p>
        <p v-if="said" class="set-good" role="status">{{ said }}</p>

        <section v-if="at" class="set-card pad nr-h">
            <div class="nr-pick">
                <label for="nr-role">{{ t('roles.pick') }}</label>
                <select
                    id="nr-role"
                    class="set-in"
                    :value="at.role.id"
                    data-testid="role"
                    @change="go"
                >
                    <option v-for="r in roles" :key="r.id" :value="r.id">{{ r.name }}</option>
                </select>
                <span class="set-chip">{{ choice(t('roles.people'), at.role.people) }}</span>
            </div>
            <p>{{ t('roles.lead') }}</p>
            <p class="set-muted">{{ t('roles.sms_note') }}</p>
        </section>

        <div
            v-if="at"
            class="set-card nt-wrap"
            role="region"
            tabindex="0"
            :aria-label="t('roles.caption', { role: at.role.name })"
        >
            <table class="nt nr" data-testid="role-grid">
                <caption class="nt-cap">
                    {{
                        t('roles.caption', { role: at.role.name })
                    }}
                </caption>
                <thead>
                    <tr>
                        <th scope="col">{{ t('table.what') }}</th>
                        <th v-for="c in CHANNELS" :key="c" scope="col">{{ name(c) }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in at.rows" :key="r.family">
                        <th scope="row">{{ r.label }}</th>
                        <td v-for="c in CHANNELS" :key="c">
                            <div class="nr-c">
                                <template v-if="r.cells[c].mandated">
                                    <span class="nr-l" :title="r.cells[c].reason ?? ''"
                                        ><b>🔒 {{ t('roles.locked') }}</b
                                        ><small
                                            >“{{ r.cells[c].reason }}” {{ r.cells[c].by }}</small
                                        ></span
                                    >
                                </template>
                                <select
                                    v-else-if="may"
                                    class="set-in"
                                    :value="value(r.cells[c])"
                                    :aria-label="
                                        t('roles.choose', { what: r.label, channel: name(c) })
                                    "
                                    :data-testid="`default-${r.family}-${c}`"
                                    @change="open(r, c, $event)"
                                >
                                    <option v-for="v in ['', 'on', 'off']" :key="v" :value="v">
                                        {{ word(v, r.cells[c]) }}
                                    </option>
                                </select>
                                <span v-else>{{ word(value(r.cells[c]), r.cells[c]) }}</span>
                                <button
                                    v-if="may"
                                    type="button"
                                    class="set-btn sm"
                                    :aria-label="
                                        t(
                                            r.cells[c].mandated
                                                ? 'roles.unlock_label'
                                                : 'roles.lock_label',
                                            { what: r.label, channel: name(c) },
                                        )
                                    "
                                    :data-testid="`lock-${r.family}-${c}`"
                                    @click="
                                        problem = '';
                                        locking = {
                                            row: r,
                                            channel: c,
                                            on: !r.cells[c].mandated,
                                        };
                                    "
                                >
                                    {{ t(r.cells[c].mandated ? 'roles.unlock' : 'roles.lock') }}
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <AskDialog
            v-if="asked && cell"
            :title="
                t('roles.ask_title', {
                    what: asked.row.label,
                    channel: name(asked.channel),
                    state: word(asked.to, cell),
                })
            "
            :yes="choice(t('roles.save'), reached)"
            :no="t('roles.cancel')"
            :busy="busy"
            :problem="problem"
            testid="default-ask"
            @yes="save"
            @no="asked = null"
        >
            <p>
                <b data-testid="reached">{{ choice(t('roles.reaches'), reached) }}</b>
            </p>
            <p v-if="cell.chose" data-testid="chose">{{ choice(t('roles.chose'), cell.chose) }}</p>
        </AskDialog>
        <AskDialog
            v-if="locking && at"
            :title="
                t(locking.on ? 'roles.lock_title' : 'roles.unlock_title', { role: at.role.name })
            "
            :yes="t(locking.on ? 'roles.lock_yes' : 'roles.unlock')"
            :no="t('roles.cancel')"
            :busy="busy"
            :problem="problem"
            :reason-label="locking.on ? t('roles.lock_reason') : ''"
            :reason-hint="t('roles.lock_hint')"
            testid="lock-ask"
            @yes="lock($event.reason)"
            @no="locking = null"
        >
            <p>
                {{
                    locking.on
                        ? t('roles.lock_body', {
                              what: locking.row.label,
                              channel: name(locking.channel),
                          })
                        : t('roles.unlock_body')
                }}
            </p>
        </AskDialog>
    </SettingsShell>
</template>

<style scoped>
.nr-h {
    display: grid;
    gap: 8px;
}
.nr-h p {
    margin: 0;
}
.nr-pick {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}
.nr-pick label {
    font-weight: 600;
}
.nr-c {
    display: flex;
    align-items: center;
    gap: 8px;
}
.nr-c .set-in {
    min-width: 138px;
}
.nr-l small {
    display: block;
    max-width: 220px;
    color: var(--ds-text-secondary);
    overflow-wrap: anywhere;
}
</style>
