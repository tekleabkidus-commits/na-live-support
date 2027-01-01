<script setup lang="ts">
// B6-S03 — the reply window (FR-21/FR-22, BR-05; rows D01–D04). Its values are rows of the settings engine
// (Doc 16 FR-08), so four eyes, history and "back to the default" work as everywhere. What Telegram has
// shown stands below them, because it wins over the number. Read-only under 1024 px (row J19).
import { computed } from 'vue';
import SettingConfirm from '@/Components/Settings/SettingConfirm.vue';
import SettingRow, { type Row } from '@/Components/Settings/SettingRow.vue';
import { useSettingRows } from '@/Components/Settings/settingRows';
import { choice, text, type Texts } from '@/Components/Settings/screens';
import SimulateExpiry from '../../../Components/Telegram/SimulateExpiry.vue';
import TelegramScreen from '../../../Components/Telegram/TelegramScreen.vue';
import WindowChip from '../../../Components/Telegram/WindowChip.vue';
import { fill, useWide, when } from '../../../Components/Telegram/designer';

type Observation = {
    account: string;
    at: string;
    configured_hours: number;
    observed_seconds: number;
    limits: boolean;
};

const props = defineProps<{
    rows: Row[];
    may: boolean;
    fourEyes: boolean;
    copy: Texts;
    shell: Texts;
    words: Texts;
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

const wide = useWide();
const readonly = computed(() => !wide.value);
const canEdit = computed(() => !readonly.value && props.may);
const says = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, key, vars);
const desk = useSettingRows({
    rows: () => props.rows,
    shell: () => props.shell,
    say: says,
    reload: ['rows', 'mostHours', 'record'],
});
const { chosen, panels, problems, waits, note, busy, changes, partly } = desk;
const applies = computed(() => props.bots.some((b) => b.mode !== 'direct'));

/** Accounts whose learned limit is under the number in force: there the number does not count. */
const capped = computed(() => {
    const shortest = new Map<string, number>();
    for (const o of props.record.filter((r) => r.limits))
        shortest.set(o.account, Math.min(o.observed_seconds, shortest.get(o.account) ?? Infinity));
    const hours = Number(props.rows.find((r) => r.key === 'telegram.business.window_hours')?.value);
    return [...shortest].filter(([, seconds]) => seconds < hours * 3600);
});
const duration = (seconds: number): string =>
    fill(props.t.duration, {
        h: Math.floor(seconds / 3600),
        m: Math.floor((seconds % 3600) / 60),
    });

const pane = { borderColor: 'var(--ds-border)', background: 'var(--ds-panel-bg)' };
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
        notice=""
        problem=""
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

            <!-- D01, D02 — the keys of this screen, each the same row as on the settings pages (Doc 16 FR-08) -->
            <section data-frame="D01" class="mt-5 text-[13px] leading-normal">
                <p v-if="partly" class="set-bad" role="alert">{{ partly }}</p>
                <p v-else-if="note" class="set-good" role="status" data-testid="saved">
                    {{ note }}
                </p>
                <div class="set-card">
                    <SettingRow
                        v-for="row in rows"
                        :key="row.key"
                        :row="row"
                        :copy="copy"
                        :data-setting="row.key"
                        :model-value="row.key in chosen ? chosen[row.key] : row.value"
                        :changed="row.key in chosen"
                        :may="canEdit"
                        :panel="panels[row.key]"
                        :problem="problems[row.key]"
                        :waiting="waits[row.key]"
                        @update:model-value="desk.change(row, $event)"
                        @reset="desk.reset(row)"
                    />
                </div>
                <p v-if="mostHours === null" class="mt-2 text-[11px]" :style="muted">
                    {{ t.range_why }}
                </p>
                <div v-if="canEdit && changes.length" class="set-acts mt-3">
                    <button
                        type="button"
                        class="set-btn p"
                        :disabled="busy"
                        data-testid="save"
                        @click="desk.save"
                    >
                        {{ busy ? says('saving') : choice(says('save'), changes.length) }}
                    </button>
                    <button
                        type="button"
                        class="set-btn"
                        data-testid="discard"
                        @click="desk.discard"
                    >
                        {{ says('discard') }}
                    </button>
                </div>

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

            <SettingConfirm :desk="desk" :words="words" :four-eyes="fourEyes" />

            <!-- D03 — what an agent sees -->
            <section data-frame="D03" class="mt-5 rounded-xl border p-5" :style="pane">
                <h2 class="text-sm font-medium">{{ t.preview_title }}</h2>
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

<style src="../../../../css/settings.css"></style>
