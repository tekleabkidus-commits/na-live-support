<script setup lang="ts">
// Doc 16 FR-01 (B7-S11): two names, two logos, one browser icon.
import { computed } from 'vue';
import { text, type Texts } from '../Settings/screens';
import PictureField from './PictureField.vue';
import type { Editor } from './desk';
import type { Picture } from './types';

const props = defineProps<{
    desk: Editor;
    copy: Texts;
    shell: Texts;
    limits: Record<string, number>;
    fresh: boolean;
    field: (path: string) => string;
    problemOf: (path: string) => string;
}>();
const i = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'identity.' + key, vars);
const theme = computed(() => props.desk.draft.theme);
const locked = computed(() => !props.desk.open.value);
const picture = (id: string | null): Picture | null =>
    id === null ? null : (props.desk.draft.assets[id] ?? null);

function took(path: 'logo_light' | 'logo_dark' | 'favicon', taken: Picture | null): void {
    if (taken) props.desk.learn({ assets: { ...props.desk.draft.assets, [taken.id]: taken } });
    props.desk.set(path, taken?.id ?? null);
    void props.desk.flush();
}
/** B7-S11 K06: the four steps that make a new company's look its own, in the order customers see them. */
interface Step {
    key: string;
    href: string;
    done: boolean;
    vars: Record<string, string>;
}
const steps = computed((): Step[] => {
    const t = theme.value;
    return [
        {
            key: 'names',
            href: '#name-company_name',
            done: t.company_name !== t.product_name,
            vars: { company: t.company_name, product: t.product_name },
        },
        { key: 'logo', href: '#pictures', done: t.logo_light !== null, vars: {} },
        {
            key: 'color',
            href: '/admin/settings/branding/colors',
            done: props.desk.draft.desk.changes.some((c) => c.startsWith('colors.')),
            vars: {},
        },
        {
            key: 'sender',
            href: '/admin/settings/branding/senders',
            done: Object.values(t.senders).some((s) => s.address !== ''),
            vars: {},
        },
    ];
});
</script>

<template>
    <section v-if="fresh" class="set-card pad" data-testid="make-it-yours">
        <h2>{{ i('start_title') }}</h2>
        <p class="set-muted">{{ i('start_body') }}</p>
        <ol class="br-start">
            <li v-for="s in steps" :key="s.key" :class="{ done: s.done }">
                <a :href="s.href">{{ i('start_' + s.key) }}</a>
                <span class="set-muted">{{
                    s.done ? '✓ ' + i('done') : i('start_' + s.key + '_body', s.vars)
                }}</span>
            </li>
        </ol>
    </section>
    <section class="set-card pad br-stack">
        <label v-for="n in ['company_name', 'product_name'] as const" :key="n" class="br-f">
            <span class="br-label">{{ field(n) }}</span>
            <input
                :id="'name-' + n"
                :value="theme[n]"
                :maxlength="limits[n]"
                :readonly="locked"
                :aria-invalid="problemOf(n) !== '' || undefined"
                :data-testid="n"
                @input="desk.set(n, ($event.target as HTMLInputElement).value)"
            />
            <span class="set-muted">{{
                i(n === 'company_name' ? 'company_help' : 'product_help')
            }}</span>
        </label>
    </section>
    <section id="pictures" class="set-card pad br-stack">
        <div class="br-two">
            <PictureField
                v-for="k in ['logo_light', 'logo_dark'] as const"
                :key="k"
                :kind="k"
                :label="field(k)"
                :picture="picture(theme[k])"
                accept=".svg,.png,image/svg+xml,image/png"
                :locked="locked"
                :copy="copy"
                :shell="shell"
                :problem="problemOf(k)"
                @taken="took(k, $event)"
            />
        </div>
        <p class="set-muted">{{ i('logo_help') }}</p>
        <PictureField
            kind="favicon"
            :label="field('favicon')"
            :help="i('favicon_help')"
            :picture="picture(theme.favicon)"
            accept=".png,image/png"
            :locked="locked"
            :copy="copy"
            :shell="shell"
            :problem="problemOf('favicon')"
            @taken="took('favicon', $event)"
        >
            <template v-if="picture(theme.favicon)">
                <div class="br-icons" data-testid="favicon-sizes">
                    <span v-for="size in [16, 32, 48, 180]" :key="size">
                        <img
                            :src="`${picture(theme.favicon)?.url}/${size}`"
                            :width="Math.min(size, 96)"
                            :height="Math.min(size, 96)"
                            alt=""
                        />
                        <span class="set-muted"
                            >{{ size }}{{ size === 180 ? ' · ' + i('favicon_touch') : '' }}</span
                        >
                    </span>
                </div>
                <p class="set-muted">{{ i('favicon_note') }}</p>
            </template>
        </PictureField>
    </section>
</template>
