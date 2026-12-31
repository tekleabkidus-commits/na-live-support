<script setup lang="ts">
// Doc 17 FR-12, FR-13: the seal of every day, what the last checks found, and a check on demand.
import { onBeforeUnmount, onMounted, ref } from 'vue';
import AuditShell from '../../../Components/Audit/AuditShell.vue';
import AuditTime from '../../../Components/Audit/AuditTime.vue';
import SealBadge from '../../../Components/Audit/SealBadge.vue';
import {
    copy,
    door,
    fieldErrors,
    number,
    type DayState,
    type PageProps,
} from '../../../Components/Audit/audit';
import { day, shiftDay } from '../../../Components/Audit/auditTime';
import { auditTabs } from '../../../Components/Audit/tabs';

type Check = {
    id: string;
    trigger: string;
    status: 'ok' | 'pending' | 'mismatch';
    day_from: string;
    day_to: string;
    entries_checked: number;
    break_day: string | null;
    break_position: number | null;
    break_kind: string | null;
    checked_at: string;
};
const props = defineProps<PageProps>();
const g = copy(props.t, 'integrity');
const c = copy(props.t, 'common');
const v = copy(props.t, 'verification');

const days = ref<DayState[]>([]);
const next = ref<string | null>(null);
const checks = ref<Check[]>([]);
const anchor = ref<{ driver: string | null; waiting: number; last_day: string | null }>({
    driver: null,
    waiting: 0,
    last_day: null,
});
const state = ref<'loading' | 'ready' | 'error'>('loading');

async function load(more = false): Promise<void> {
    const answer = await door(
        'GET',
        '/admin/audit/days' + (more && next.value ? '?before=' + next.value : ''),
    );
    if (!answer.ok) {
        state.value = 'error';
        return;
    }
    const page = answer.json as unknown as {
        days: DayState[];
        next: string | null;
        checks: Check[];
        anchor: typeof anchor.value;
    };
    days.value = more ? [...days.value, ...page.days] : page.days;
    next.value = page.next;
    checks.value = page.checks;
    anchor.value = page.anchor;
    state.value = 'ready';
}
onMounted(() => load());

const from = ref(shiftDay(props.today, -7));
const to = ref(shiftDay(props.today, -1));
const started = ref(false);
const error = ref('');
let timer = 0;
async function verify(): Promise<void> {
    const before = checks.value[0]?.id;
    const answer = await door('POST', '/admin/audit/days/verify', {
        from: from.value,
        to: to.value,
    });
    started.value = answer.ok;
    error.value = answer.ok ? '' : (Object.values(fieldErrors(answer))[0] ?? c('error'));
    let looks = 0;
    const look = async (): Promise<void> => {
        await load();
        if (checks.value[0]?.id === before && ++looks < 40) timer = window.setTimeout(look, 1500);
        else started.value = false;
    };
    if (answer.ok) timer = window.setTimeout(look, 1000);
}
onBeforeUnmount(() => window.clearTimeout(timer));

const LOOKS = { ok: 'ok', pending: '', mismatch: 'bad' };
function result(check: Check): string {
    if (check.status !== 'mismatch') return g('result.' + check.status);
    return (
        g('result.mismatch', {
            day: day(check.break_day ?? ''),
            position: check.break_position ?? '?',
        }) + (check.break_kind ? ` (${v('kind.' + check.break_kind)})` : '')
    );
}
</script>

<template>
    <AuditShell
        :t="t"
        :tabs="auditTabs(t, can)"
        active="integrity"
        :title="g('title')"
        :sub="g('sub')"
        :breaks="breaks"
    >
        <template #actions>
            <a
                v-if="can['audit.export']"
                class="bo-btn"
                href="/admin/audit/exports?source=verification"
                >{{ g('report') }}</a
            >
        </template>
        <p v-if="state === 'loading'" role="status" class="au-card au-pad">{{ c('loading') }}</p>
        <div v-else-if="state === 'error'" class="au-card bo-empty" role="alert">
            <b>{{ c('error') }}</b>
            <button type="button" class="bo-btn" @click="load()">{{ c('retry') }}</button>
        </div>
        <template v-else>
            <p class="bo-readnote au-flat" data-testid="anchor-state">
                {{
                    anchor.driver === null
                        ? g('anchor_off')
                        : anchor.waiting > 0
                          ? g('anchor_waiting', { count: number(anchor.waiting) })
                          : g('anchor_ok', { day: anchor.last_day ? day(anchor.last_day) : '–' })
                }}
            </p>
            <section class="au-card" aria-labelledby="checks">
                <h3 id="checks" class="au-pad au-title">
                    {{ g('checks') }}
                </h3>
                <form class="au-filters au-flush" @submit.prevent="verify">
                    <label class="au-field">
                        <span>{{ g('verify_from') }}</span>
                        <input
                            v-model="from"
                            type="date"
                            required
                            :max="to"
                            data-testid="verify-from"
                        />
                    </label>
                    <label class="au-field">
                        <span>{{ g('verify_to') }}</span>
                        <input
                            v-model="to"
                            type="date"
                            required
                            :min="from"
                            :max="today"
                            data-testid="verify-to"
                        />
                    </label>
                    <button type="submit" class="bo-btn" :disabled="started" data-testid="verify">
                        {{ g('verify') }}
                    </button>
                    <span v-if="started" role="status">{{ g('verify_started') }}</span>
                    <span v-if="error" role="alert" class="au-error">{{ error }}</span>
                </form>
                <p v-if="checks.length === 0" class="au-pad au-muted">{{ g('no_checks') }}</p>
                <div v-else class="au-scroll">
                    <table class="au-table" data-testid="checks-table">
                        <caption class="sr-only">
                            {{
                                g('table_checks')
                            }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ g('check_when') }}</th>
                                <th scope="col">{{ g('check_range') }}</th>
                                <th scope="col">{{ g('check_result') }}</th>
                                <th scope="col">{{ g('entries') }}</th>
                                <th scope="col">{{ g('check_by') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="check in checks" :key="check.id" :data-check="check.status">
                                <td>
                                    <AuditTime
                                        :at="check.checked_at"
                                        :timezone="timezone"
                                        :label="c('utc')"
                                    />
                                </td>
                                <td>
                                    {{ day(check.day_from)
                                    }}<template v-if="check.day_to !== check.day_from">
                                        – {{ day(check.day_to) }}</template
                                    >
                                </td>
                                <td>
                                    <span class="bo-chip au-long" :class="LOOKS[check.status]">{{
                                        result(check)
                                    }}</span>
                                </td>
                                <td>{{ number(check.entries_checked) }}</td>
                                <td>{{ g('trigger.' + check.trigger) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
            <section class="au-card" aria-labelledby="days">
                <h3 id="days" class="au-pad au-title">{{ g('days') }}</h3>
                <div class="au-scroll">
                    <table class="au-table" data-testid="days-table">
                        <caption class="sr-only">
                            {{
                                g('table_days')
                            }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ g('day') }}</th>
                                <th scope="col">{{ g('state') }}</th>
                                <th scope="col">{{ g('entries') }}</th>
                                <th scope="col">{{ g('sealed_at') }}</th>
                                <th scope="col">{{ g('anchor') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in days" :key="item.day" :data-day="item.day">
                                <th scope="row">
                                    <a :href="`/admin/audit/log?from=${item.day}&to=${item.day}`">{{
                                        day(item.day)
                                    }}</a>
                                </th>
                                <td class="au-seal">
                                    <SealBadge :state="item.state" :t="t" />
                                    <span
                                        v-if="item.state === 'mismatch' && item.kind"
                                        class="au-error"
                                    >
                                        {{ v('kind.' + item.kind) }}</span
                                    >
                                    <span v-if="item.retroactive" class="au-muted">
                                        {{ v('retroactive') }}</span
                                    >
                                </td>
                                <td>{{ item.entries === null ? '–' : number(item.entries) }}</td>
                                <td>
                                    <AuditTime
                                        v-if="item.sealed_at"
                                        :at="item.sealed_at"
                                        :timezone="timezone"
                                        :label="c('utc')"
                                    /><template v-else>–</template>
                                </td>
                                <td>
                                    {{
                                        item.anchored === null
                                            ? g('no_anchor')
                                            : item.anchored
                                              ? g('anchored')
                                              : g('not_anchored')
                                    }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p v-if="next" class="au-pad">
                    <button type="button" class="bo-btn" @click="load(true)">
                        {{ c('more') }}
                    </button>
                </p>
            </section>
        </template>
    </AuditShell>
</template>
