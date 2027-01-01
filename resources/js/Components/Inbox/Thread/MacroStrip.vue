<script setup lang="ts">
// Beside the reply box: the placeholders still to fill in (B12-S03 — the pill without its braces, a
// press selects it), what the macros in this reply do beside their words (Doc 12 FR-14's chips), and
// what they did not do (EC-09: never silently).
import type { InsertedMacro, MacroOutcome } from '../../../lib/macros';

const props = defineProps<{
    unfilled: { name: string }[];
    going: InsertedMacro[];
    outcomes: MacroOutcome[];
    t: Record<string, string>;
}>();
defineEmits<{ (e: 'fill'): void; (e: 'drop', id: string): void; (e: 'close-outcomes'): void }>();

const does = (macro: InsertedMacro, between: string): string =>
    macro.actions.map((action) => action.label).join(between);
const dropLabel = (macro: InsertedMacro): string =>
    (props.t.drop ?? '').replace(':what', () => does(macro, ', '));
const notDone = (one: MacroOutcome): string =>
    (props.t['outcome_' + one.outcome] ?? '').replace(':what', () => one.label);
</script>

<template>
    <div v-if="unfilled.length > 0 || going.length > 0 || outcomes.length > 0" class="px-3 pt-2">
        <div
            v-if="unfilled.length > 0"
            id="macro-unfilled"
            role="status"
            data-testid="macro-unfilled"
            class="flex flex-wrap items-center gap-1.5 rounded-md border px-2.5 py-2 text-[11.5px]"
            :style="{
                background: 'var(--ds-warn-bg)',
                borderColor: 'var(--ds-warn-border)',
                color: 'var(--ds-warn-text)',
            }"
        >
            {{
                unfilled.length === 1
                    ? t.unfilled_one
                    : (t.unfilled ?? '').replace(':count', String(unfilled.length))
            }}
            <button
                v-for="name in new Set(unfilled.map((one) => one.name))"
                :key="name"
                type="button"
                data-testid="macro-unfilled-pill"
                class="min-h-6 rounded px-1.5 font-semibold max-md:min-h-11"
                :style="{ background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' }"
                :aria-label="(t.fill ?? '').replace(':name', () => name)"
                @click="$emit('fill')"
            >
                {{ name }}
            </button>
        </div>

        <ul
            v-if="going.length > 0"
            data-testid="macro-going"
            class="mt-1 flex flex-wrap items-center gap-1 text-[11px]"
            :aria-label="t.goes_with"
        >
            <li aria-hidden="true" :style="{ color: 'var(--ds-text-secondary)' }">
                {{ t.goes_with }}
            </li>
            <li
                v-for="macro in going"
                :key="macro.id"
                class="inline-flex items-center gap-1 rounded-full border px-2 py-0.5"
                :style="{ borderColor: 'var(--ds-border-strong)', color: 'var(--ds-text-primary)' }"
            >
                {{ does(macro, ' · ') }}
                <button
                    type="button"
                    data-testid="macro-going-drop"
                    class="min-h-6 min-w-6 max-md:min-h-11 max-md:min-w-11"
                    :aria-label="dropLabel(macro)"
                    @click="$emit('drop', macro.id)"
                >
                    ✕
                </button>
            </li>
        </ul>

        <div
            v-if="outcomes.length > 0"
            role="status"
            data-testid="macro-outcomes"
            class="mt-1 flex items-start gap-2 rounded-md px-2.5 py-1.5 text-[11.5px]"
            :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
        >
            <ul class="min-w-0 flex-1">
                <li v-for="one in outcomes" :key="one.label" :data-outcome="one.outcome">
                    {{ notDone(one) }}
                </li>
            </ul>
            <button
                type="button"
                data-testid="macro-outcomes-close"
                class="min-h-6 min-w-6 max-md:min-h-11 max-md:min-w-11"
                :aria-label="t.outcomes_close"
                @click="$emit('close-outcomes')"
            >
                ✕
            </button>
        </div>
    </div>
</template>
