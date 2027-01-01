<script setup lang="ts">
// B6-S03 — the reply window (FR-21/FR-22, BR-05; rows D01–D04). Two values are the company's:
// the hours, and whether the assignee is notified. They are saved through the settings door
// (Doc 01 FR-07: checked, audited, one version per save). What Telegram has shown stands next to
// the number, because it wins over it. Read-only under 1024 px (row J19).
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import SimulateExpiry from '../../../Components/Telegram/SimulateExpiry.vue';
import TelegramScreen from '../../../Components/Telegram/TelegramScreen.vue';
import WindowChip from '../../../Components/Telegram/WindowChip.vue';
import { fill, useLeaveGuard, useWide, when } from '../../../Components/Telegram/designer';
import { useTelegramAdmin } from '../../../Components/Telegram/telegramAdmin';

type Setting<T> = {
    value: T;
    version: number | null;
    changed: boolean;
    by: string | null;
    at: string | null;
};
type Observation = {
    account: string;
    at: string;
    configured_hours: number;
    observed_seconds: number;
    limits: boolean;
};

const props = defineProps<{
    hours: Setting<number>;
    notify: Setting<boolean>;
    closingHours: number;
    mostHours: number | null; // BR-05: no connected account can use more than this
    record: Observation[];
    bots: { username: string; mode: 'direct' | 'business' | 'hybrid' }[];
    samples: { open: string; closing: string };
    staging: boolean;
    windows: { id: string; ticket: number | null; closes: string | null }[];
    can: Record<string, boolean>;
    t: Record<string, string>;
    nav: Record<string, string>;
    shared: Record<string, string>;
    tabs: { key: string; href: string; label: string; active: boolean }[];
}>();

const DEFAULT_HOURS = 24;
const wide = useWide();
const readonly = computed(() => !wide.value);
const canEdit = computed(() => !readonly.value && (props.can['settings.edit'] ?? false));
const hours = ref<number | string>(props.hours.value);
watch(
    () => [props.hours.value, props.hours.version],
    () => (hours.value = props.hours.value),
);
const { busy, notice, problem, errors, send } = useTelegramAdmin(() => props.shared.failed ?? '');

const max = computed(() => props.mostHours ?? DEFAULT_HOURS);
const unsaved = computed(() => Number(hours.value) !== props.hours.value || hours.value === '');
const outOfRange = computed(
    () =>
        hours.value === '' ||
        !Number.isInteger(Number(hours.value)) ||
        Number(hours.value) < 1 ||
        Number(hours.value) > max.value,
);
useLeaveGuard(unsaved);
const applies = computed(() => props.bots.some((b) => b.mode !== 'direct'));

/** Accounts whose learned limit is under the number in force: there the number does not count. */
const capped = computed(() => {
    const shortest = new Map<string, number>();
    for (const o of props.record.filter((r) => r.limits))
        shortest.set(o.account, Math.min(o.observed_seconds, shortest.get(o.account) ?? Infinity));
    return [...shortest].filter(([, seconds]) => seconds < props.hours.value * 3600);
});
const duration = (seconds: number): string =>
    fill(props.t.duration, {
        h: Math.floor(seconds / 3600),
        m: Math.floor((seconds % 3600) / 60),
    });

async function save(key: string, setting: Setting<unknown>, value: unknown): Promise<boolean> {
    const answer = await send(key, 'PUT', `/api/staff/settings/${key}`, {
        value,
        version: setting.version,
    });
    // Also after a refusal: it may say that a colleague was faster.
    router.reload({ only: ['hours', 'notify', 'mostHours', 'record'] });
    return answer !== null;
}
async function saveHours(): Promise<void> {
    if (await save('telegram.business.window_hours', props.hours, Number(hours.value)))
        notice.value = props.t.saved ?? '';
}
async function saveNotify(e: Event): Promise<void> {
    const box = e.target as HTMLInputElement;
    if (await save('telegram.window.closing_notify', props.notify, box.checked))
        notice.value = props.t.notify_saved ?? '';
    else box.checked = props.notify.value;
}
async function reset(): Promise<void> {
    const answer = await send(
        'reset',
        'DELETE',
        '/api/staff/settings/telegram.business.window_hours',
    );
    router.reload({ only: ['hours', 'mostHours', 'record'] });
    if (answer) notice.value = props.t.saved ?? '';
}

const pane = { borderColor: 'var(--ds-border)', background: 'var(--ds-panel-bg)' };
const quiet = { borderColor: 'var(--ds-border-strong)', color: 'var(--ds-text-secondary)' };
const muted = { color: 'var(--ds-text-secondary)' };
const warn = {
    borderColor: 'var(--ds-warn-text)',
    background: 'var(--ds-warn-bg)',
    color: 'var(--ds-warn-text)',
};
const chips = computed(() => ({
    closesIn: props.t.chip_closes_in ?? '',
    expired: props.t.chip_expired ?? '',
    noWindow: props.t.chip_no_window ?? '',
}));
</script>

<template>
    <TelegramScreen
        :nav="nav"
        :title="t.title ?? ''"
        :subtitle="t.intro ?? ''"
        :tabs="tabs"
        :notice="notice"
        :problem="errors.value ? '' : problem"
    >
        <div class="max-w-[760px]">
            <p
                v-if="readonly || !canEdit"
                data-frame="D-readonly"
                class="mt-3 rounded-lg border px-3 py-2 text-xs"
                :style="{
                    borderColor: 'var(--ds-border-strong)',
                    background: 'var(--ds-inset-bg)',
                    ...muted,
                }"
            >
                {{ readonly ? t.readonly_notice : t.no_right }}
            </p>

            <!-- §B — a bot in Direct mode has no window; say so instead of showing dead controls -->
            <div
                v-if="!applies"
                data-frame="D-direct"
                role="status"
                class="mt-4 rounded-lg border px-4 py-3 text-xs"
                :style="{ borderColor: 'var(--ds-border)', background: 'var(--ds-inset-bg)' }"
            >
                <strong class="block text-sm">{{ t.direct_title }}</strong>
                {{ bots.length ? t.direct_body : t.none_body }}
                <a
                    v-if="tabs.some((tab) => tab.key === 'bots')"
                    href="/admin/telegram/bots"
                    class="mt-1 block font-medium underline"
                    >{{ t.open_bots }}</a
                >
            </div>

            <!-- D01 — window_hours with its provenance (Doc 01 §8) -->
            <section data-frame="D01" class="mt-5 rounded-xl border p-5" :style="pane">
                <form novalidate @submit.prevent="saveHours">
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <label class="block text-sm font-medium" for="win-hours">{{
                                t.window_hours_label
                            }}</label>
                            <p class="mt-0.5 text-xs" :style="muted">{{ t.window_hours_help }}</p>
                        </div>
                        <span class="flex flex-none items-center gap-2 text-sm">
                            <input
                                id="win-hours"
                                v-model="hours"
                                type="number"
                                inputmode="numeric"
                                min="1"
                                :max="max"
                                step="1"
                                :readonly="!canEdit"
                                :aria-invalid="
                                    (unsaved && outOfRange) || errors.value ? true : undefined
                                "
                                aria-describedby="win-hours-bounds win-hours-problem"
                                data-setting="window_hours"
                                class="min-h-[44px] w-20 rounded-lg border px-3 py-2 text-end text-sm"
                                :style="{
                                    borderColor:
                                        (unsaved && outOfRange) || errors.value
                                            ? 'var(--ds-danger-text)'
                                            : 'var(--ds-border-strong)',
                                    background: canEdit
                                        ? 'var(--ds-panel-bg)'
                                        : 'var(--ds-inset-bg)',
                                    color: 'var(--ds-text-primary)',
                                }"
                            />
                            {{ t.hours_unit }}
                        </span>
                    </div>
                    <p id="win-hours-bounds" class="mt-2 text-[11px]" :style="muted">
                        {{ fill(t.window_hours_bounds, { max }) }}
                        <template v-if="mostHours === null">· {{ t.range_why }}</template>
                    </p>
                    <p
                        id="win-hours-problem"
                        role="alert"
                        class="text-xs"
                        :style="{ color: 'var(--ds-danger-text)' }"
                    >
                        {{ errors.value || (unsaved && outOfRange ? fill(t.range, { max }) : '') }}
                    </p>
                    <div v-if="unsaved && canEdit" class="mt-3 flex flex-wrap items-center gap-2">
                        <span class="text-xs" :style="muted">{{
                            fill(t.unsaved, { value: props.hours.value })
                        }}</span>
                        <button
                            type="button"
                            data-action="discard"
                            class="ms-auto min-h-[44px] rounded-lg border px-4 text-sm font-medium"
                            :style="quiet"
                            @click="hours = props.hours.value"
                        >
                            {{ t.discard }}
                        </button>
                        <button
                            type="submit"
                            data-action="save-hours"
                            :disabled="outOfRange || busy !== ''"
                            class="min-h-[44px] rounded-lg px-4 text-sm font-semibold"
                            :style="
                                outOfRange || busy
                                    ? { background: 'var(--ds-inset-bg)', ...muted }
                                    : {
                                          background: 'var(--ds-accent)',
                                          color: 'var(--ds-accent-contrast)',
                                      }
                            "
                        >
                            {{ busy === 'telegram.business.window_hours' ? t.saving : t.save }}
                        </button>
                    </div>
                    <div v-else class="mt-2 flex flex-wrap items-center gap-3 text-[11px]">
                        <span data-testid="provenance" :style="muted">{{
                            props.hours.changed
                                ? fill(t.changed_by, {
                                      name: props.hours.by ?? '',
                                      when: when(props.hours.at),
                                  })
                                : t.is_default
                        }}</span>
                        <button
                            v-if="props.hours.changed && canEdit && max >= DEFAULT_HOURS"
                            type="button"
                            data-action="reset-hours"
                            :disabled="busy !== ''"
                            class="min-h-[44px] rounded-lg border px-3 text-xs font-medium"
                            :style="quiet"
                            @click="reset"
                        >
                            {{ t.reset }}
                        </button>
                    </div>
                </form>

                <!-- D02 — Telegram allows less: said beside the number it overrules -->
                <div
                    v-for="[account, seconds] in capped"
                    :key="account"
                    data-frame="D02"
                    role="status"
                    class="mt-3 rounded-lg border px-3 py-2 text-xs"
                    :style="warn"
                >
                    <strong>{{ t.learned_title }}</strong>
                    {{ fill(t.learned_body, { account, observed: duration(seconds) }) }}
                </div>
            </section>

            <!-- D03 — the warning, and what an agent sees -->
            <section data-frame="D03" class="mt-5 rounded-xl border p-5" :style="pane">
                <h2 class="text-sm font-medium">{{ t.closing_title }}</h2>
                <p class="mt-0.5 text-xs" :style="muted">
                    {{ fill(t.closing_help, { hours: closingHours }) }}
                </p>
                <label class="mt-2 flex min-h-[44px] items-center gap-2 text-sm">
                    <input
                        type="checkbox"
                        data-setting="closing_notify"
                        class="size-4 flex-none"
                        :checked="notify.value"
                        :disabled="!canEdit || busy !== ''"
                        @change="saveNotify"
                    />
                    {{ t.notify_label }}
                </label>
                <h3 class="mt-3 text-xs font-semibold">{{ t.preview_title }}</h3>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    <WindowChip :expires-at="samples.open" state="open" :labels="chips" />
                    <WindowChip :expires-at="samples.closing" state="closing" :labels="chips" />
                    <WindowChip :expires-at="samples.closing" state="expired" :labels="chips" />
                </div>
            </section>

            <!-- D02 — the calibration record -->
            <section
                data-frame="D02-record"
                class="mt-5 rounded-xl border p-5"
                :style="{ borderColor: 'var(--ds-border)', background: 'var(--ds-panel-soft)' }"
            >
                <h2 class="text-sm font-semibold">{{ t.calibration_title }}</h2>
                <p class="mt-1 text-xs" :style="muted">
                    {{ record.length ? t.record_help : t.calibration_none }}
                </p>
                <ul class="mt-2 space-y-1 text-xs">
                    <li v-for="o in record" :key="`${o.account}-${o.at}`" data-testid="observation">
                        {{ when(o.at) }} · {{ o.account }} ·
                        {{
                            fill(t.record_line, {
                                configured: o.configured_hours,
                                observed: duration(o.observed_seconds),
                            })
                        }}
                        <template v-if="!o.limits">· {{ t.record_too_short }}</template>
                    </li>
                </ul>
            </section>

            <!-- D04 — the simulator, staging only -->
            <section
                v-if="can['telegram.bots.manage']"
                data-frame="D04"
                class="mt-5 rounded-xl border p-5"
                :style="pane"
            >
                <SimulateExpiry
                    :staging="staging"
                    :readonly="readonly"
                    :windows="windows"
                    :words="shared"
                />
            </section>
        </div>
    </TelegramScreen>
</template>
