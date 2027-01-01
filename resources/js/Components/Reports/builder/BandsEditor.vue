<script setup lang="ts">
// B5-H05: the target bands of a card. Each has an upper end, a meaning and its own words, because the card prints them as
// text beside the colour. Times are typed in minutes; the store keeps seconds.
import { computed, useId } from 'vue';
import type { Say } from '../shell/words';
import type { Band } from './types';

const props = defineProps<{ bands: Band[]; unit: string; better: string; say: Say }>();
const emit = defineEmits<{ change: [bands: Band[]] }>();
const id = useId();

const TONES: Band['tone'][] = ['good', 'warning', 'bad', 'neutral'];
const factor = computed(() => (props.unit === 'seconds' ? 60 : 1));
const measure = computed(() => props.say(`inspect.band_unit_${props.unit}`));

const shown = (band: Band): string =>
    band.upto === null ? '' : String(Math.round((band.upto / factor.value) * 1000) / 1000);

function order(bands: Band[]): Band[] {
    return [...bands].sort((a, b) => (a.upto ?? Infinity) - (b.upto ?? Infinity));
}
function edit(at: number, part: Partial<Band>): void {
    emit(
        'change',
        props.bands.map((band, i) => (i === at ? { ...band, ...part } : band)),
    );
}
function limit(at: number, text: string): void {
    const value = Number(text.replace(',', '.'));
    if (text.trim() === '' || !Number.isFinite(value)) return;
    emit(
        'change',
        order(
            props.bands.map((band, i) =>
                i === at ? { ...band, upto: value * factor.value } : band,
            ),
        ),
    );
}
function add(): void {
    const ends = props.bands.flatMap((band) => (band.upto === null ? [] : [band.upto]));
    const open = props.bands.some((band) => band.upto === null);
    const last = ends.length ? Math.max(...ends) : 0;
    const good = props.better === 'up' ? 'bad' : 'good';
    emit(
        'change',
        order([
            ...props.bands,
            props.bands.length > 0 && !open
                ? { upto: null, tone: good === 'good' ? 'bad' : 'good', text: '' }
                : {
                      upto: last > 0 ? last * 2 : props.unit === 'seconds' ? 240 : 10,
                      tone: ends.length === 0 ? good : 'warning',
                      text: '',
                  },
        ]),
    );
}
</script>

<template>
    <fieldset class="rb-bands">
        <legend class="rb-label">{{ say('inspect.bands') }}</legend>
        <ul v-if="bands.length">
            <li v-for="(band, i) in bands" :key="i" class="rb-band" :class="`is-${band.tone}`">
                <label v-if="band.upto !== null" class="rb-band-u">
                    <span aria-hidden="true">≤</span>
                    <input
                        type="text"
                        inputmode="decimal"
                        :value="shown(band)"
                        :aria-label="`${say('inspect.band_upto')} ${measure}`"
                        data-testid="band-upto"
                        @change="limit(i, ($event.target as HTMLInputElement).value)"
                    />
                    <span>{{ measure }}</span>
                </label>
                <span v-else class="rb-band-u">{{ say('inspect.band_above') }}</span>
                <select
                    :value="band.tone"
                    :aria-label="say('inspect.band_tone')"
                    data-testid="band-tone"
                    @change="
                        edit(i, {
                            tone: ($event.target as HTMLSelectElement).value as Band['tone'],
                        })
                    "
                >
                    <option v-for="tone in TONES" :key="tone" :value="tone">
                        {{ say(`inspect.tone_${tone}`) }}
                    </option>
                </select>
                <button
                    type="button"
                    class="rp-x"
                    :aria-label="say('inspect.band_remove')"
                    @click="
                        emit(
                            'change',
                            bands.filter((_, at) => at !== i),
                        )
                    "
                >
                    <span aria-hidden="true">✕</span>
                </button>
                <input
                    :id="`${id}-${i}`"
                    type="text"
                    maxlength="80"
                    class="rb-band-t"
                    :value="band.text"
                    :placeholder="say('inspect.band_text')"
                    :aria-label="say('inspect.band_text')"
                    data-testid="band-text"
                    @change="edit(i, { text: ($event.target as HTMLInputElement).value })"
                />
            </li>
        </ul>
        <button
            v-if="bands.length < 5"
            type="button"
            class="rp-btn"
            data-testid="band-add"
            @click="add"
        >
            <span aria-hidden="true">+</span> {{ say('inspect.band_add') }}
        </button>
        <p class="rb-hint">{{ say('inspect.bands_note') }}</p>
    </fieldset>
</template>
