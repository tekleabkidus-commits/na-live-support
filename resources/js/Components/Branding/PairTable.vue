<script setup lang="ts">
// Doc 16 FR-04, §9, §13: pairs of colors with the measured contrast as a number and the result as a word.
import { text, type Texts } from '../Settings/screens';
import type { Pair } from './types';

const props = defineProps<{
    pairs: Pair[];
    names: Record<string, string>;
    places: Record<string, string>;
    copy: Texts;
}>();
const c = (key: string): string => text(props.copy, 'colors.' + key);
</script>

<template>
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
            <tr v-for="p in pairs" :key="p.key" :data-testid="'pair-' + p.key">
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
</template>
