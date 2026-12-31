<script setup lang="ts">
// Doc 16 FR-01, FR-04, BR-02 (B7-S12): three colors, one font, and every pair measured while somebody
// types. The result is a word and a sign beside a number, never a color alone (§13).
import { computed, ref } from 'vue';
import { choice, text, type Texts } from '../Settings/screens';
import ColorField from './ColorField.vue';
import FindingCard from './FindingCard.vue';
import type { Editor } from './desk';
import type { Finding } from './types';

const props = defineProps<{
    desk: Editor;
    copy: Texts;
    fonts: string[];
    standard: Record<string, string>;
    names: Record<string, string>;
    places: Record<string, string>;
    field: (path: string) => string;
    findings: Finding[];
    /** One customer sentence in both launch languages: is it this product's text that survives the font? (B7-S12 L07) */
    said: Record<string, string>;
}>();
const emit = defineEmits<{ fix: [{ path: string; value: unknown }] }>();
const c = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'colors.' + key, vars);
const theme = computed(() => props.desk.draft.theme);
const locked = computed(() => !props.desk.open.value);
const pairs = computed(() => props.desk.draft.report?.pairs ?? []);
const bad = computed(() => pairs.value.filter((p) => !p.passes).length);
const all = ref(false);
/** Those that fail first; of the ones that pass, five until somebody wants them all (B7-S12 L04). */
const shown = computed(() => {
    const order = [...pairs.value].sort((a, b) => Number(a.passes) - Number(b.passes));
    return all.value ? order : order.slice(0, Math.max(5, bad.value));
});
const FIXED = [
    ['state_open', '●', 'status-open'],
    ['late', '▲', 'sla-breach'],
    ['note', '🔒', 'note'],
    ['ai', '✦', 'ai'],
] as const;
</script>

<template>
    <FindingCard
        v-for="f in findings"
        :key="f.field"
        stops
        :finding="f"
        :locked="locked"
        :no-way="c('no_way')"
        @fix="emit('fix', $event)"
    />
    <section class="set-card pad br-stack">
        <ColorField
            v-for="k in ['primary', 'accent', 'surface'] as const"
            :id="k"
            :key="k"
            :label="field('colors.' + k)"
            :help="c(k + '_help')"
            :value="theme.colors[k]"
            :locked="locked"
            :pick="c('pick', { field: field('colors.' + k) })"
            :standard="standard[k]"
            :standard-label="c('standard')"
            @set="desk.set('colors.' + k, $event)"
        />
        <p class="set-muted">{{ c('night') }}</p>
    </section>
    <section class="set-card pad" data-testid="matrix">
        <div class="br-row">
            <h2>{{ c('matrix') }}</h2>
            <span class="set-chip" data-testid="matrix-sum">{{
                bad
                    ? '⚠ ' + choice(c('some_fail'), bad)
                    : '✓ ' + c('all_pass', { count: pairs.length })
            }}</span>
        </div>
        <p class="set-muted">{{ c('floor') }}</p>
        <table class="br-table">
            <thead>
                <tr>
                    <th scope="col">{{ c('col_pair') }}</th>
                    <th scope="col">{{ c('col_place') }}</th>
                    <th scope="col">{{ c('col_ratio') }}</th>
                    <th scope="col">{{ c('col_result') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="p in shown" :key="p.key" :data-testid="'pair-' + p.key">
                    <th scope="row">
                        <span
                            class="br-sw"
                            :style="{ background: p.bg, color: p.fg }"
                            aria-hidden="true"
                            >Aa</span
                        >
                        {{ names[p.key] }}
                    </th>
                    <td>{{ places[p.key] }}</td>
                    <td>{{ p.ratio.toFixed(1) }}:1</td>
                    <td :class="{ no: !p.passes }">
                        {{ p.passes ? '✓ ' + c('pass') : '✕ ' + c('fail') }}
                    </td>
                </tr>
            </tbody>
        </table>
        <button v-if="pairs.length > 5" type="button" class="set-link" @click="all = !all">
            {{ all ? c('less') : c('more') }}
        </button>
    </section>
    <section class="set-card pad br-stack">
        <label class="br-f">
            <span class="br-label">{{ field('font') }}</span>
            <select
                :value="theme.font"
                :disabled="locked"
                data-testid="font"
                @change="desk.set('font', ($event.target as HTMLSelectElement).value)"
            >
                <option v-for="f in fonts" :key="f" :value="f">{{ c('fonts.' + f) }}</option>
            </select>
            <span class="set-muted">{{ c('font_help') }}</span>
        </label>
        <div class="br-specimen" :style="{ fontFamily: desk.draft.tokens.font }">
            <p v-for="l in ['am', 'en']" :key="l" :lang="l">{{ said[l] }}</p>
        </div>
    </section>
    <section class="set-card pad">
        <h2>{{ c('fixed') }}</h2>
        <p class="set-muted">{{ c('fixed_body') }}</p>
        <p class="br-fixed">
            <span
                v-for="[key, sign, token] in FIXED"
                :key="key"
                :style="{ background: `var(--ds-${token}-bg)`, color: `var(--ds-${token}-fg)` }"
                >{{ sign }} {{ text(copy, 'mock.' + key) }}</span
            >
        </p>
    </section>
</template>
