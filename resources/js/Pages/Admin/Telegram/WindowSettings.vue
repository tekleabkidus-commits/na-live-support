<script setup lang="ts">
// B6-S03 — Reply-window administration (FR-21; rows D01–D04). At 1440 the
// window_hours + closing settings are EDITABLE (C2: drawn operator editing ⇒
// tenant_editable true); at 375 the surface is READ-ONLY behind the viewport
// notice (row J19, Doc 16 §9). D04 is the calibration record + the staging-
// only simulator. Tokens only; both colourways; the WindowChip is the SHARED
// component Doc 07 consumes.
import StopButton from '@/Components/Backoffice/StopButton.vue';
import { computed } from 'vue';
import SettingConfirm from '@/Components/Settings/SettingConfirm.vue';
import SettingRow, { type Row } from '@/Components/Settings/SettingRow.vue';
import { useSettingRows } from '@/Components/Settings/settingRows';
import { choice, text, useWide, type Texts } from '@/Components/Settings/screens';
import WindowChip from '../../../Components/Telegram/WindowChip.vue';

const props = defineProps<{
    rows: Row[];
    may: boolean;
    fourEyes: boolean;
    copy: Texts;
    shell: Texts;
    words: Texts;
    calibration: { observed_hours: number | null; connection: string } | null;
    staging: boolean; // D04 simulator is staging-only
    sampleExpiry: string | null; // for the shared chip preview
    t: Record<string, string>;
}>();

const wide = useWide();
const readonly = computed(() => !wide.value); // row J19
const says = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, key, vars);
const desk = useSettingRows({
    rows: () => props.rows,
    shell: () => props.shell,
    say: says,
    reload: ['rows'],
});
const { chosen, panels, problems, waits, note, busy, changes, partly } = desk;
</script>

<template>
    <div
        class="min-h-screen"
        :style="{ background: 'var(--ds-page-bg)', color: 'var(--ds-text-primary)' }"
    >
        <StopButton strip />
        <div class="mx-auto max-w-[760px] px-4 py-6 sm:px-6">
            <h1 class="text-lg font-semibold">{{ t.title }}</h1>

            <!-- Row J19 viewport notice — read-only on small screens -->
            <p
                v-if="readonly"
                data-frame="D-readonly"
                class="mt-3 rounded-lg border px-3 py-2 text-xs"
                :style="{
                    borderColor: 'var(--ds-border-strong)',
                    background: 'var(--ds-inset-bg)',
                    color: 'var(--ds-text-muted)',
                }"
            >
                {{ t.readonly_notice }}
            </p>

            <!-- D01/D02: the keys of this screen, each the same row as on the settings pages -->
            <section data-frame="D01" class="mt-6 text-[13px] leading-normal">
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
                        :may="may && !readonly"
                        :panel="panels[row.key]"
                        :problem="problems[row.key]"
                        :waiting="waits[row.key]"
                        @update:model-value="desk.change(row, $event)"
                        @reset="desk.reset(row)"
                    />
                </div>
                <div v-if="may && !readonly && changes.length" class="set-acts mt-3">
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
            </section>
            <SettingConfirm :desk="desk" :words="words" :four-eyes="fourEyes" />

            <!-- The SHARED window chip preview (Doc 07 consumes the same one) -->
            <section data-frame="D03" class="mt-6 flex items-center gap-3">
                <span class="text-xs" :style="{ color: 'var(--ds-text-muted)' }">{{
                    t.preview_label
                }}</span>
                <WindowChip
                    :expires-at="sampleExpiry"
                    :state="sampleExpiry ? 'closing' : 'none'"
                    :labels="{
                        closesIn: t.chip_closes_in ?? '',
                        expired: t.chip_expired ?? '',
                        noWindow: t.chip_no_window ?? '',
                    }"
                />
            </section>

            <!-- D04 — calibration record + staging-only simulator -->
            <section
                data-frame="D04"
                class="mt-6 rounded-xl border p-5"
                :style="{ borderColor: 'var(--ds-border)', background: 'var(--ds-panel-soft)' }"
            >
                <h2 class="text-sm font-semibold" :style="{ color: 'var(--ds-text-primary)' }">
                    {{ t.calibration_title }}
                </h2>
                <p
                    v-if="calibration"
                    class="mt-2 text-sm"
                    :style="{ color: 'var(--ds-text-secondary)' }"
                >
                    {{ t.calibration_observed }} <strong>{{ calibration.observed_hours }}h</strong>
                </p>
                <p v-else class="mt-2 text-sm" :style="{ color: 'var(--ds-text-muted)' }">
                    {{ t.calibration_none }}
                </p>

                <!-- simulate-window-expiry is STAGING ONLY (FR-30) -->
                <button
                    v-if="staging && !readonly"
                    type="button"
                    data-action="simulate-expiry"
                    class="mt-3 min-h-[44px] rounded-lg border px-4 text-sm font-medium"
                    :style="{
                        borderColor: 'var(--ds-border-strong)',
                        color: 'var(--ds-text-secondary)',
                    }"
                >
                    {{ t.simulate_expiry }}
                </button>
            </section>
        </div>
    </div>
</template>

<style src="../../../../css/settings.css"></style>
