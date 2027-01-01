<script setup lang="ts">
// Doc 15 FR-17 (B5-I07 … I11, I13): the schedules of the company, with the next run, the format and the owner; the stopped
// ones say why and carry the step that repairs them.
import { computed, onMounted, ref } from 'vue';
import ReportShell from '../../Components/Reports/shell/ReportShell.vue';
import { DoorError, knock } from '../../Components/Reports/shell/doors';
import { useDialog } from '../../Components/Reports/shell/useDialog';
import { sayer, type Copy } from '../../Components/Reports/shell/words';
import type { Ask, Chosen } from '../../Components/Reports/shell/ask';
import DeliveryHistory from '../../Components/Reports/exports/DeliveryHistory.vue';
import ScheduleEditor from '../../Components/Reports/exports/ScheduleEditor.vue';
import { yourTime, type Schedule } from '../../Components/Reports/exports/exports';

const props = defineProps<{
    copy: Copy;
    pages: Copy;
    can: Record<string, boolean>;
    schedules: Schedule[];
    targets: { kind: string; key: string; title: string }[];
    zone: string;
    /** the company's offset today: "+03:00" */
    offset: string;
    scope: string;
    presets: string[];
    dimensions: string[];
    extras: Record<string, string[]>;
    draft: { target: { kind: string; key: string }; ask: Ask; chosen: Chosen[] } | null;
    /** the schedule the bell points at */
    open: string | null;
}>();
const say = sayer(props.copy);
const pageSay = sayer(props.pages);

const list = ref(props.schedules);
const editing = ref<Schedule | 'new' | null>(props.draft !== null ? 'new' : null);
const history = ref<Schedule | null>(null);
const dropping = ref<Schedule | null>(null);
const dropBox = ref<HTMLElement | null>(null);
const dropOpen = computed(() => dropping.value !== null);
useDialog(dropOpen, dropBox, () => (dropping.value = null));
const busy = ref(false);
const wrong = ref<{ id: string; text: string } | null>(null);
const said = ref('');

onMounted(() => {
    if (props.open !== null)
        document
            .querySelector(`[data-testid="schedule-${CSS.escape(props.open)}"]`)
            ?.scrollIntoView({ block: 'center' });
});

type Answer = { id: string; schedules: Schedule[] };
const nextOf = (id: string): string => list.value.find((one) => one.id === id)?.next ?? '';

function saved(answer: Answer): void {
    list.value = answer.schedules;
    editing.value = null;
    said.value = say('schedules.saved', { next: nextOf(answer.id) });
    if (props.draft !== null)
        window.history.replaceState(window.history.state, '', '/reports/schedules'); // a reload must not open it again
}
async function act(one: Schedule, path: string, body: unknown, words: string): Promise<void> {
    busy.value = true;
    wrong.value = null;
    try {
        const answer = await knock<Answer>(`/reports/schedules/${one.id}/${path}`, {
            method: 'POST',
            body,
        });
        list.value = answer.schedules;
        said.value = say(words, { next: nextOf(one.id) });
    } catch (error) {
        wrong.value = { id: one.id, text: told(error) };
    }
    busy.value = false;
}
const told = (error: unknown): string =>
    error instanceof DoorError && error.message !== '' ? error.message : say('page.action_failed');

async function drop(): Promise<void> {
    const one = dropping.value;
    if (one === null) return;
    busy.value = true;
    try {
        await knock(`/reports/schedules/${one.id}`, { method: 'DELETE' });
        list.value = list.value.filter((other) => other.id !== one.id);
        said.value = say('schedules.deleted');
    } catch (error) {
        wrong.value = { id: one.id, text: told(error) };
    }
    dropping.value = null;
    busy.value = false;
}
function repair(one: Schedule, fix: string): void {
    if (fix === 'edit') editing.value = one;
    else if (fix === 'dashboard')
        window.location.assign(`/reports/dashboards/${one.paused?.dashboard ?? ''}`);
    else
        void act(
            one,
            'resume',
            { take: fix === 'take' || fix === 'refresh', swap: fix === 'swap' },
            'schedules.resumed',
        );
}
const FIX: Record<string, string> = {
    take: 'schedules.take',
    refresh: 'schedules.refresh',
    swap: 'schedules.swap',
    resume: 'schedules.resume',
    edit: 'schedules.choose_other',
    dashboard: 'schedules.open_dashboard',
};
</script>

<template>
    <ReportShell :copy="pages" active="schedules" :title="say('schedules.title')">
        <template #sub>{{ say('schedules.sub') }}</template>
        <template #actions>
            <a href="/reports/exports" class="rp-btn">{{ say('schedules.exports') }}</a>
            <button
                v-if="can['reports.export']"
                type="button"
                class="rp-btn p"
                data-testid="schedule-new"
                @click="editing = 'new'"
            >
                {{ say('schedules.new') }}
            </button>
        </template>
        <p v-if="said" class="rx-said" role="status" data-testid="schedules-said">{{ said }}</p>

        <section v-if="list.length > 0" class="rp-card rx-table" data-testid="schedules-list">
            <div class="rx-tr rx-th" aria-hidden="true">
                <span>{{ say('schedules.column.name') }}</span
                ><span>{{ say('schedules.column.next') }}</span
                ><span>{{ say('schedules.column.format') }}</span
                ><span>{{ say('schedules.column.owner') }}</span
                ><span></span>
            </div>
            <article
                v-for="one in list"
                :key="one.id"
                class="rx-schedule"
                :class="{ paused: one.state === 'paused', marked: one.id === open }"
                :data-testid="'schedule-' + one.id"
                :data-state="one.state"
            >
                <div class="rx-tr">
                    <div class="rx-tr-name">
                        <h2>
                            {{ one.name }}
                            <span v-if="one.paused" class="rx-badge warn"
                                ><span aria-hidden="true">◷</span>
                                {{ say('schedules.paused') }}</span
                            >
                        </h2>
                        <p>{{ one.recipients_text }} · {{ one.when }}</p>
                        <p>{{ one.what }}</p>
                        <p
                            v-if="
                                one.state === 'active' &&
                                one.last !== null &&
                                one.last !== 'delivered'
                            "
                            class="rx-last"
                        >
                            <span aria-hidden="true">▲</span> {{ say('schedules.last_failed') }}
                        </p>
                    </div>
                    <span class="rx-mono rx-next"
                        >{{ one.next ?? '—'
                        }}<small
                            v-if="yourTime(one.next_at, say)"
                            data-testid="schedule-your-time"
                            >{{ yourTime(one.next_at, say) }}</small
                        ></span
                    >
                    <span>{{ say('dialog.format_name.' + one.format) }}</span>
                    <span
                        >{{ one.owner
                        }}<template v-if="one.mine"> ({{ say('schedules.you') }})</template></span
                    >
                    <div class="rx-tr-acts">
                        <button
                            type="button"
                            class="rp-btn"
                            :aria-label="`${say('schedules.history')}: ${one.name}`"
                            data-testid="schedule-history-open"
                            @click="history = one"
                        >
                            {{ say('schedules.history') }}
                        </button>
                        <button
                            v-if="can['reports.export']"
                            type="button"
                            class="rp-btn"
                            :aria-label="`${say('schedules.edit')}: ${one.name}`"
                            data-testid="schedule-edit"
                            @click="editing = one"
                        >
                            {{ say('schedules.edit') }}
                        </button>
                        <button
                            v-if="one.state === 'active'"
                            type="button"
                            class="rp-btn"
                            :disabled="busy"
                            :aria-label="`${say('schedules.pause')}: ${one.name}`"
                            data-testid="schedule-pause"
                            @click="act(one, 'pause', {}, 'schedules.was_paused')"
                        >
                            {{ say('schedules.pause') }}
                        </button>
                        <button
                            type="button"
                            class="rp-btn"
                            :aria-label="`${say('schedules.delete')}: ${one.name}`"
                            data-testid="schedule-delete"
                            @click="dropping = one"
                        >
                            {{ say('schedules.delete') }}
                        </button>
                    </div>
                </div>
                <div v-if="one.paused" class="rx-paused">
                    <p>{{ one.paused.text }}</p>
                    <div class="rx-acts">
                        <button
                            v-for="fix in one.paused.fixes"
                            :key="fix"
                            type="button"
                            class="rp-btn rx-fix"
                            :disabled="busy"
                            :data-testid="'fix-' + fix"
                            @click="repair(one, fix)"
                        >
                            {{ say(FIX[fix] ?? '', { name: one.paused.instead ?? '' }) }}
                        </button>
                    </div>
                </div>
                <p v-if="wrong?.id === one.id" class="rx-wrong rx-row-wrong" role="alert">
                    {{ wrong.text }}
                </p>
            </article>
        </section>
        <div v-else class="rp-card rx-empty" data-testid="schedules-empty">
            <h2>{{ say('schedules.empty') }}</h2>
            <p>{{ say('schedules.empty_text') }}</p>
            <button
                v-if="can['reports.export']"
                type="button"
                class="rp-btn p"
                @click="editing = 'new'"
            >
                {{ say('schedules.new') }}
            </button>
        </div>

        <ScheduleEditor
            v-if="editing !== null"
            :schedule="editing === 'new' ? null : editing"
            :draft="editing === 'new' ? draft : null"
            :targets="targets"
            :zone="zone"
            :offset="offset"
            :scope="scope"
            :presets="presets"
            :dimensions="dimensions"
            :own-dimensions="extras"
            :say="say"
            :page-say="pageSay"
            @close="editing = null"
            @saved="saved"
        />
        <DeliveryHistory
            v-if="history !== null"
            :schedule="history"
            :say="say"
            @close="history = null"
        />
        <Teleport to="body">
            <div v-if="dropping !== null" class="rp-veil rx-veil" @click.self="dropping = null">
                <div
                    ref="dropBox"
                    class="rx-box"
                    role="alertdialog"
                    aria-modal="true"
                    aria-labelledby="rx-drop"
                    tabindex="-1"
                    data-testid="schedule-drop"
                >
                    <div class="rx-body rx-confirm">
                        <div>
                            <span class="rx-badge bad"
                                ><span aria-hidden="true">▲</span> {{ say('confirm.badge') }}</span
                            >
                        </div>
                        <h2 id="rx-drop" class="rx-title">
                            {{ say('schedules.delete_title', { name: dropping.name }) }}
                        </h2>
                        <p>
                            {{
                                say('schedules.delete_text', {
                                    recipients: dropping.recipients_text,
                                })
                            }}
                        </p>
                        <div class="rx-two">
                            <button
                                type="button"
                                class="rp-btn"
                                data-autofocus
                                @click="dropping = null"
                            >
                                {{ say('schedules.back') }}
                            </button>
                            <button
                                type="button"
                                class="rp-btn p"
                                :disabled="busy"
                                data-testid="schedule-drop-yes"
                                @click="drop"
                            >
                                {{ say('schedules.delete_yes') }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>
    </ReportShell>
</template>
