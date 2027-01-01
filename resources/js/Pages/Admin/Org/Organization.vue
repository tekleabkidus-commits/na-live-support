<script setup lang="ts">
// Doc 11 §8/§9/§13 — Backoffice → Organization (B5-S09 J01–J15, B5-S10 J17, J20, J21). This page holds the frame, the
// three tabs and every door they knock on; Components/Org draws the parts. A change is saved where it is made, the page
// brings itself up to date without losing its place, and a refusal stands beside the control that caused it.
import { computed, nextTick, provide, ref, toRef, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { useBackofficeNav } from '../../../Components/Backoffice/backofficeNav';
import { useComplianceNav } from '../../../Components/Backoffice/complianceNav';
import StopButton from '../../../Components/Backoffice/StopButton.vue';
import { useTelegramNav } from '../../../Components/Backoffice/telegramNav';
import DepartmentsTab from '../../../Components/Org/DepartmentsTab.vue';
import NewEntry from '../../../Components/Org/NewEntry.vue';
import QueuesTab from '../../../Components/Org/QueuesTab.vue';
import TeamsTab from '../../../Components/Org/TeamsTab.vue';
import {
    ORG,
    type Dept,
    type Kind,
    type Person,
    type Queue,
    type Team,
} from '../../../Components/Org/types';
import { followFocus } from '../../../Components/Org/useOrder';
import { useReportNav } from '../../../Components/Reports/shell/nav';
import '../../../Components/Org/org.css';

const props = defineProps<{
    can: Record<string, boolean>;
    copy: Record<string, unknown>;
    departments: Dept[];
    teams: Team[];
    queues: Queue[];
    staff: Person[];
    brokenRules: { id: string; name: string }[];
    starvationMinutes: number;
    capacityDefault: number;
}>();
// eslint-disable-next-line @typescript-eslint/no-explicit-any
const t = props.copy as any;
const telegram = useTelegramNav();
const { nav, shows } = useBackofficeNav();
const compliance = useComplianceNav();
const reports = useReportNav();
const menu = ref(false);

// ── where the person is: in the address, so a reload or a way back lands on the same open row ──
const TABS = ['departments', 'teams', 'queues'] as const;
type Tab = (typeof TABS)[number];
const asked = new URLSearchParams(window.location.search);
const tab = ref<Tab>(TABS.find((one) => one === asked.get('tab')) ?? 'departments');
const openDept = ref<string | null>(tab.value === 'departments' ? asked.get('open') : null);
const openQueue = ref<string | null>(tab.value === 'queues' ? asked.get('open') : null);
watch([tab, openDept, openQueue], () => {
    const query = new URLSearchParams();
    if (tab.value !== 'departments') query.set('tab', tab.value);
    const open =
        tab.value === 'queues'
            ? openQueue.value
            : tab.value === 'departments'
              ? openDept.value
              : null;
    if (open !== null) query.set('open', open);
    const search = query.toString();
    window.history.replaceState(
        window.history.state,
        '',
        window.location.pathname + (search === '' ? '' : '?' + search),
    );
});
function arrow(event: KeyboardEvent): void {
    const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;
    if (step === 0) return;
    event.preventDefault();
    tab.value = TABS[(TABS.indexOf(tab.value) + step + TABS.length) % TABS.length]!;
    void nextTick(() => document.getElementById('org-tab-' + tab.value)?.focus());
}

// ── the doors ──
const busy = ref(false);
const failed = ref<{ at: string; text: string } | null>(null);
const heard = ref('');
const conflict = ref<{
    at: string;
    url: string;
    body: Record<string, unknown>;
    name: string;
} | null>(null);
const conflictBox = ref<HTMLElement | null>(null);

function tr(text: string, fill: Record<string, string | number>): string {
    let out = text ?? '';
    for (const key of Object.keys(fill).sort((a, b) => b.length - a.length))
        out = out.replaceAll(':' + key, String(fill[key]));
    return out;
}
function announce(text: string): void {
    // The same sentence twice is read once: a no-break space makes it a new one.
    heard.value = heard.value === text ? text + '\u00a0' : text;
}
function refresh(): Promise<void> {
    return new Promise((resolve) =>
        router.reload({
            only: ['departments', 'teams', 'queues', 'staff', 'brokenRules'],
            onFinish: () => resolve(),
        }),
    );
}
async function knock(url: string, body: Record<string, unknown>): Promise<Response | null> {
    return (
        fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(
                    document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '',
                ),
            },
            body: JSON.stringify(body),
        })
            // An answer from somewhere else is the sign-in page: nothing was saved.
            .then((response) => (response.redirected ? null : response))
            .catch(() => null)
    );
}
async function reason(response: Response | null): Promise<string> {
    const answer = (await response?.json().catch(() => null)) as { refusal_code?: string } | null;
    return t.refused[answer?.refusal_code ?? ''] ?? t.refused.other;
}
async function send(
    at: string,
    url: string,
    body: Record<string, unknown>,
    said?: string,
    name = '',
): Promise<boolean> {
    if (busy.value) return false;
    busy.value = true;
    failed.value = null;
    try {
        const response = await knock(url, body);
        if (response?.status === 409) {
            conflict.value = { at, url, body, name };
            await nextTick();
            conflictBox.value?.scrollIntoView({ block: 'center' });
            conflictBox.value?.focus();
            return false;
        }
        if (!response?.ok) {
            failed.value = { at, text: await reason(response) };
            return false;
        }
        await refresh();
        announce(said ?? t.saved);
        return true;
    } finally {
        busy.value = false;
    }
}
/** B5-J20: nothing was overwritten; the person who came second decides. */
async function keepMine(): Promise<void> {
    const mine = conflict.value;
    if (mine === null) return;
    conflict.value = null;
    await send(
        mine.at,
        mine.url,
        { ...mine.body, expected_updated_at: null },
        undefined,
        mine.name,
    );
}
async function reloadTheirs(): Promise<void> {
    conflict.value = null;
    await refresh();
    announce(t.conflict.theirs);
}

/** Every row whose place changed is written with its new place: two rows that shared a number part here as well. */
async function place<Row extends { id: string; position: number }>(
    rows: Row[],
    moved: Row,
    to: number,
    write: (row: Row, position: number) => Promise<Response | null>,
    name: string,
): Promise<boolean> {
    const from = rows.findIndex((row) => row.id === moved.id);
    if (busy.value || from === -1 || to < 0 || to >= rows.length || from === to) return false;
    const next = rows.filter((row) => row.id !== moved.id);
    next.splice(to, 0, moved);
    busy.value = true;
    failed.value = null;
    try {
        for (const [position, row] of next.entries()) {
            if (row.position === position) continue;
            const response = await write(row, position);
            if (!response?.ok) {
                failed.value = { at: 'order', text: await reason(response) };
                break;
            }
        }
        await refresh();
        if (failed.value === null) announce(tr(t.moved, { name, n: to + 1, of: rows.length }));
    } finally {
        busy.value = false;
    }
    return failed.value === null;
}

const newOne = ref<{ kind: Kind; departmentId?: string } | null>(null);
const NEW: Record<Tab, { kind: Kind; right: string }> = {
    departments: { kind: 'department', right: 'org.departments.manage' },
    teams: { kind: 'team', right: 'org.teams.manage' },
    queues: { kind: 'queue', right: 'org.queues.manage' },
};
const departments = computed(() =>
    [...props.departments].sort((a, b) => a.position - b.position || a.slug.localeCompare(b.slug)),
);

provide(ORG, {
    t,
    can: props.can,
    departments,
    teams: toRef(props, 'teams'),
    queues: toRef(props, 'queues'),
    staff: toRef(props, 'staff'),
    starvationMinutes: props.starvationMinutes,
    capacityDefault: props.capacityDefault,
    busy,
    failed,
    tr,
    send,
    refresh,
    announce,
    saveDepartment: (dept, changes, at) =>
        send(
            at ?? 'department:' + dept.id,
            `/admin/organization/departments/${dept.id}`,
            { ...changes, expected_updated_at: dept.updated_at ?? 'never' },
            undefined,
            dept.label,
        ),
    saveQueue: (queue, changes, at, said) =>
        send(
            at ?? 'queue:' + queue.id,
            `/admin/organization/queues/${queue.id}`,
            { ...changes, expected_updated_at: queue.updated_at ?? 'never' },
            said,
            queue.name,
        ),
    // ADR 0022: the doors that already existed.
    addPerson: (kind, id, userId) => {
        const url = {
            department: `/admin/organization/departments/${id}/access`,
            team: `/admin/organization/teams/${id}/members/add`,
            queue: `/admin/organization/queues/${id}/members/add`,
        }[kind];
        return send('add:' + id, url, { user_id: userId });
    },
    removeQueueMember: (queue, member) =>
        member.via === 'temporary'
            ? send('out:' + queue.id, `/inbox/queues/${queue.id}/pull-in/${member.user_id}/end`, {})
            : send('out:' + queue.id, `/admin/organization/queues/${queue.id}/members/remove`, {
                  user_id: member.user_id,
              }),
    linkTeam: (queue, teamId, on) =>
        send(
            'teams:' + queue.id,
            on
                ? `/admin/organization/queues/${queue.id}/teams/add`
                : `/admin/organization/queues/${queue.id}/teams/remove`,
            { team_id: teamId },
        ),
    removeTeamMember: async (teamId, userId) => {
        failed.value = null;
        const response = await knock(`/admin/organization/teams/${teamId}/members/remove`, {
            user_id: userId,
        });
        // The row and its button are gone: the page starts afresh, on this same tab.
        if (response?.ok) window.location.reload();
        else failed.value = { at: 'out:' + teamId, text: t.teams.remove_failed };
    },
    saveTeam: (team, name) =>
        send('team:' + team.id, `/admin/organization/teams/${team.id}`, { name }),
    deleteTeam: (team) =>
        send('team:' + team.id, `/admin/organization/teams/${team.id}/delete`, {}, t.teams.deleted),
    deactivateQueue: (queue) =>
        send('stop:' + queue.id, `/admin/organization/queues/${queue.id}/deactivate`, {}),
    make: (kind, body) =>
        send(
            'new',
            {
                department: `/admin/organization/departments`,
                team: `/admin/organization/teams`,
                queue: `/admin/organization/queues`,
            }[kind],
            body,
            t.create.done,
        ),
    moveDepartment: async (dept, to) => {
        const from = departments.value.findIndex((one) => one.id === dept.id);
        const write = (row: Dept, position: number) =>
            knock(`/admin/organization/departments/${row.id}/reorder`, { position });
        if (await place(departments.value, dept, to, write, dept.label))
            await followFocus(dept.slug, to - from);
    },
    moveQueue: async (queue, to) => {
        const rows = props.queues.filter((one) => one.department_id === queue.department_id);
        const from = rows.findIndex((one) => one.id === queue.id);
        const write = (row: Queue, position: number) =>
            knock(`/admin/organization/queues/${row.id}`, { position });
        if (await place(rows, queue, to, write, queue.name)) await followFocus(queue.id, to - from);
    },
    startNew: (kind, departmentId) => {
        failed.value = null;
        newOne.value = { kind, departmentId };
    },
});
const summary = computed(() => {
    const say = (what: string, n: number): string =>
        n === 1 ? t.counts[what + '_one'] : tr(t.counts[what], { n });
    return tr(t.summary, {
        departments: say('departments', props.departments.length),
        teams: say('teams', props.teams.length),
        queues: say('queues', props.queues.length),
    });
});
function showDepartment(id: string): void {
    openDept.value = id;
    tab.value = 'departments';
}
</script>

<template>
    <div class="og">
        <!-- J01: the drawn chrome; Doc 16 owns the live Backoffice shell -->
        <header class="og-top">
            <button
                type="button"
                class="og-menu"
                :aria-label="t.nav.menu"
                :aria-expanded="menu"
                aria-controls="org-nav"
                data-testid="org-menu"
                @click="menu = !menu"
            >
                <span aria-hidden="true">☰</span>
            </button>
            <span class="og-logo">{{ t.nav.backoffice }}</span>
            <h1>{{ t.title }}</h1>
            <StopButton class="ms-auto" />
        </header>
        <div class="og-body">
            <nav id="org-nav" :aria-label="t.nav.backoffice" class="og-nav" :class="{ open: menu }">
                <p>{{ t.nav.backoffice }}</p>
                <span class="on" aria-current="page">{{ t.nav.organization }}</span>
                <a href="/admin/staff" data-testid="org-nav-people">{{ t.nav.people }}</a>
                <span>{{ t.nav.channels }}</span>
                <a v-if="telegram" :href="telegram.href" data-testid="nav-telegram">{{
                    telegram.label
                }}</a>
                <!-- P-NAV (S12, countersigned): the three siblings Doc 12 now owns are REAL links; the drawn set is unchanged. -->
                <a
                    v-for="[key, href] in [
                        ['sla', '/admin/workflow/sla'],
                        ['automation', '/admin/workflow/rules'],
                        ['hours', '/admin/workflow/hours'],
                    ]"
                    v-show="shows(key === 'automation' ? 'rules' : String(key))"
                    :key="key"
                    :href="href"
                    :data-testid="`org-nav-${key}`"
                    >{{ t.nav[key!] }}</a
                >
                <a v-if="reports" :href="reports.entry.href" data-testid="org-nav-reports">{{
                    reports.entry.label
                }}</a>
                <a
                    v-for="entry in compliance"
                    :key="entry.key"
                    :href="entry.href"
                    :data-testid="'bo-nav-' + entry.key"
                    >{{ entry.label }}</a
                >
                <a v-if="nav.settings" :href="nav.settings.href" data-testid="nav-settings">{{
                    nav.settings.label
                }}</a>
            </nav>
            <main class="og-main" :aria-busy="busy">
                <div class="og-head">
                    <div>
                        <h2>{{ t.title }}</h2>
                        <p>
                            {{ summary }}
                        </p>
                    </div>
                    <button
                        v-if="can[NEW[tab].right]"
                        type="button"
                        class="og-btn p"
                        :data-testid="'org-new-' + NEW[tab].kind"
                        @click="((failed = null), (newOne = { kind: NEW[tab].kind }))"
                    >
                        {{ t['new_' + NEW[tab].kind] }}
                    </button>
                </div>
                <div class="og-tabs" role="tablist" :aria-label="t.title" @keydown="arrow">
                    <button
                        v-for="key in TABS"
                        :id="'org-tab-' + key"
                        :key="key"
                        type="button"
                        role="tab"
                        :aria-selected="tab === key"
                        aria-controls="org-panel"
                        :tabindex="tab === key ? 0 : -1"
                        :data-testid="'org-tab-' + key"
                        @click="tab = key"
                    >
                        {{ t.tabs[key] }}
                    </button>
                </div>
                <div
                    id="org-panel"
                    class="og-panel"
                    role="tabpanel"
                    :aria-labelledby="'org-tab-' + tab"
                >
                    <!-- J20: the conflict card — nothing overwritten, the operator chooses. -->
                    <div
                        v-if="conflict"
                        ref="conflictBox"
                        class="og-stop red"
                        role="alert"
                        tabindex="-1"
                        data-testid="org-conflict"
                    >
                        <b>{{ tr(t.conflict.title, { name: conflict.name }) }}</b>
                        <p>{{ t.conflict.body }}</p>
                        <div class="og-acts">
                            <button
                                type="button"
                                class="og-btn"
                                data-testid="org-conflict-reload"
                                @click="void reloadTheirs()"
                            >
                                {{ t.conflict.reload }}
                            </button>
                            <button
                                type="button"
                                class="og-btn danger"
                                data-testid="org-conflict-keep"
                                @click="void keepMine()"
                            >
                                {{ t.conflict.keep }}
                            </button>
                        </div>
                    </div>
                    <DepartmentsTab v-if="tab === 'departments'" v-model:open="openDept" />
                    <TeamsTab v-else-if="tab === 'teams'" />
                    <QueuesTab
                        v-else
                        v-model:open="openQueue"
                        :broken-rules="brokenRules"
                        @department="showDepartment"
                    />
                </div>
            </main>
        </div>
        <p class="og-only-sr" role="status" data-testid="org-heard">{{ heard }}</p>
        <NewEntry
            v-if="newOne"
            :kind="newOne.kind"
            :department-id="newOne.departmentId"
            @close="newOne = null"
        />
    </div>
</template>
