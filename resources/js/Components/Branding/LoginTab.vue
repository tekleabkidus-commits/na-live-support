<script setup lang="ts">
// Doc 16 FR-01, EC-09 (B7-S13): the ground of the sign-in page and the line under "Sign in". Over a
// picture the texts are measured where they stand, on a computer and on a phone.
import { computed } from 'vue';
import { text, type Texts } from '../Settings/screens';
import ColorField from './ColorField.vue';
import FindingCard from './FindingCard.vue';
import PerLanguage from './PerLanguage.vue';
import PictureField from './PictureField.vue';
import type { Editor } from './desk';
import type { Finding, Language, Picture } from './types';

const props = defineProps<{
    desk: Editor;
    copy: Texts;
    shell: Texts;
    languages: Language[];
    limits: Record<string, number>;
    regions: Record<string, string>;
    screens: Record<string, string>;
    field: (path: string) => string;
    findings: Finding[];
    badLanguages: (path: string) => string[];
}>();
const emit = defineEmits<{ fix: [{ path: string; value: unknown }] }>();
const l = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'login.' + key, vars);
const theme = computed(() => props.desk.draft.theme);
const locked = computed(() => !props.desk.open.value);
const report = computed(() => props.desk.draft.report);
const ink = computed(() => report.value?.pairs.find((p) => p.key === 'ink_on_login') ?? null);
const picture = computed(() => {
    const id = theme.value.login.image;
    return id === null ? null : (props.desk.draft.assets[id] ?? null);
});
function took(taken: Picture | null): void {
    if (taken) props.desk.learn({ assets: { ...props.desk.draft.assets, [taken.id]: taken } });
    props.desk.set('login.image', taken?.id ?? null);
    void props.desk.flush();
}
</script>

<template>
    <FindingCard
        v-for="f in findings"
        :key="f.field"
        stops
        :finding="f"
        :locked="locked"
        :no-way="text(copy, 'colors.no_way')"
        @fix="emit('fix', $event)"
    />
    <section class="set-card pad br-stack">
        <fieldset class="br-f">
            <legend>{{ l('background') }}</legend>
            <span class="br-seg">
                <button
                    v-for="b in ['color', 'image'] as const"
                    :key="b"
                    type="button"
                    :aria-pressed="theme.login.background === b"
                    :disabled="locked"
                    :data-testid="'ground-' + b"
                    @click="desk.set('login.background', b)"
                >
                    {{ l(b === 'color' ? 'solid' : 'image') }}
                </button>
            </span>
        </fieldset>
        <template v-if="theme.login.background === 'color'">
            <ColorField
                id="login"
                :label="field('login.color')"
                :help="ink ? l('color_note', { ratio: ink.ratio.toFixed(1) }) : ''"
                :value="theme.login.color"
                :locked="locked"
                :pick="text(copy, 'colors.pick', { field: field('login.color') })"
                @set="desk.set('login.color', $event)"
            />
        </template>
        <template v-else>
            <PictureField
                kind="login_background"
                :label="field('login.image')"
                :help="l('image_help')"
                :picture="picture"
                accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                :locked="locked"
                :copy="copy"
                :shell="shell"
                @taken="took"
            />
            <label class="br-f">
                <span class="br-label">{{ l('scrim') }}: {{ theme.login.scrim }}%</span>
                <input
                    type="range"
                    min="0"
                    max="90"
                    step="10"
                    :value="theme.login.scrim"
                    :disabled="locked"
                    data-testid="scrim"
                    @input="
                        desk.set('login.scrim', Number(($event.target as HTMLInputElement).value))
                    "
                />
            </label>
            <table v-if="report?.regions.length" class="br-table" data-testid="regions">
                <caption class="set-muted">
                    {{
                        l('regions')
                    }}
                </caption>
                <thead>
                    <tr>
                        <th scope="col">{{ l('region') }}</th>
                        <th scope="col">{{ text(copy, 'colors.col_ratio') }}</th>
                        <th scope="col">{{ text(copy, 'colors.col_result') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in report.regions" :key="r.key + r.screen">
                        <th scope="row">{{ regions[r.key] }}, {{ screens[r.screen] }}</th>
                        <td>{{ r.ratio.toFixed(1) }}:1</td>
                        <td :class="{ no: !r.passes }">
                            {{
                                r.passes
                                    ? '✓ ' + text(copy, 'colors.pass')
                                    : '✕ ' + text(copy, 'colors.fail')
                            }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </template>
    </section>
    <section class="set-card pad">
        <PerLanguage
            id="welcome"
            :label="l('welcome')"
            :help="l('welcome_help')"
            :languages="languages"
            :values="theme.login.welcome"
            :most="limits['login.welcome'] ?? 60"
            :locked="locked"
            :count="l('count')"
            :bad="badLanguages('login.welcome')"
            @set="(code, value) => desk.set('login.welcome.' + code, value)"
        />
    </section>
</template>
