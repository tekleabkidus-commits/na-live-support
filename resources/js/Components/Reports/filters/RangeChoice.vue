<script setup lang="ts">
// F04: the date range. Days of the company's time zone, both ends included. The grain follows from the length and is
// said here and under the title, because a chart whose bars changed their size in silence lies about its shape.
import { computed, ref, useId, watch } from 'vue';
import type { Grain, Range } from '../types';
import type { Say } from '../shell/words';

const props = defineProps<{ range: Range; presets: string[]; grain: Grain; say: Say }>();
const emit = defineEmits<{ choose: [range: Range] }>();

const id = useId();
const custom = ref(props.range.preset === 'custom');
const from = ref(props.range.from);
const to = ref(props.range.to);
const wrong = ref('');
// by its words, not by the object: a page that is drawn again must not take the half-filled days away
watch(
    [() => props.range.preset, () => props.range.from, () => props.range.to],
    ([preset, first, last], [had]) => {
        if (preset !== had) custom.value = preset === 'custom';
        from.value = first;
        to.value = last;
    },
);

const named = computed(() => props.presets.filter((preset) => preset !== 'custom'));
const GRAINS: Grain[] = ['hour', 'day', 'week', 'month'];

function show(): void {
    wrong.value =
        from.value === '' || to.value === ''
            ? props.say('range.missing')
            : to.value < from.value
              ? props.say('range.wrong_order')
              : '';
    if (wrong.value === '') emit('choose', { preset: 'custom', from: from.value, to: to.value });
}
</script>

<template>
    <div class="rp-range" data-testid="range-choice">
        <div class="rp-range-list" role="group" :aria-label="say('range.label')">
            <button
                v-for="(preset, index) in named"
                :key="preset"
                type="button"
                class="rp-opt"
                :class="{ on: !custom && range.preset === preset }"
                :aria-pressed="!custom && range.preset === preset"
                :data-autofocus="index === 0 || undefined"
                :data-testid="'range-' + preset"
                @click="emit('choose', { preset, from: '', to: '' })"
            >
                {{ say('range.' + preset) }}
            </button>
            <button
                type="button"
                class="rp-opt"
                :class="{ on: custom }"
                :aria-expanded="custom"
                data-testid="range-custom"
                @click="custom = true"
            >
                {{ say('range.custom') }}
            </button>
        </div>
        <form v-if="custom" class="rp-range-days" novalidate @submit.prevent="show">
            <label :for="id + 'from'"
                >{{ say('range.from') }}
                <input
                    :id="id + 'from'"
                    v-model="from"
                    type="date"
                    :max="to || undefined"
                    class="rp-in"
                    :aria-invalid="wrong !== ''"
                    :aria-describedby="wrong ? id + 'wrong' : id + 'note'"
                    data-testid="range-from"
                />
            </label>
            <label :for="id + 'to'"
                >{{ say('range.to') }}
                <input
                    :id="id + 'to'"
                    v-model="to"
                    type="date"
                    :min="from || undefined"
                    class="rp-in"
                    :aria-invalid="wrong !== ''"
                    :aria-describedby="wrong ? id + 'wrong' : id + 'note'"
                    data-testid="range-to"
                />
            </label>
            <button type="submit" class="rp-btn p" data-testid="range-apply">
                {{ say('range.apply') }}
            </button>
            <p v-if="wrong" :id="id + 'wrong'" role="alert" class="rp-wrong">{{ wrong }}</p>
        </form>
        <p :id="id + 'note'" class="rp-hint">{{ say('range.note') }}</p>
        <dl class="rp-grains" :aria-label="say('range.grains')">
            <div v-for="one in GRAINS" :key="one" :class="{ on: one === grain }">
                <dt>{{ say('range.grain_' + one) }}</dt>
                <dd>
                    {{ say('grain.' + one)
                    }}<template v-if="one === grain"> — {{ say('range.in_use') }}</template>
                </dd>
            </div>
        </dl>
    </div>
</template>

<style>
.rp-range-list {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
.rp-opt {
    min-height: 32px;
    padding: 4px 11px;
    border: 1px solid var(--ds-border);
    border-radius: 7px;
    background: var(--ds-panel-soft);
    color: var(--ds-text-primary);
    font: inherit;
    font-size: 12px;
    cursor: pointer;
}
.rp-opt:hover {
    background: var(--ds-row-hover);
}
.rp-opt.on {
    border-color: var(--ds-accent);
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
    font-weight: 600;
}
.rp-range-days {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 8px;
    margin-top: 10px;
}
.rp-range-days label {
    display: grid;
    gap: 3px;
    flex: 1 1 130px;
    font-size: 11.5px;
    font-weight: 600;
    color: var(--ds-text-secondary);
}
.rp-grains {
    display: grid;
    gap: 4px;
    margin: 8px 0 0;
}
.rp-grains div {
    display: flex;
    gap: 12px;
    padding: 5px 9px;
    border-radius: 6px;
    background: var(--ds-panel-soft);
    font-size: 11.5px;
}
.rp-grains dt {
    width: 110px;
    flex: none;
    color: var(--ds-text-muted);
}
.rp-grains dd {
    margin: 0;
}
.rp-grains .on {
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
    font-weight: 600;
}
.rp-grains .on dt {
    color: inherit;
}
@media (max-width: 639px) {
    .rp-opt,
    .rp-in {
        min-height: 44px;
    }
}
</style>
