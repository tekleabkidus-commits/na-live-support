<script setup lang="ts">
// Doc 16 FR-01, FR-04, SEC-02 (B7-S15): the copyright line and the links customers follow. The host an
// address leads to stands under it, because the danger is a link called "Privacy" that leads elsewhere.
import { computed, nextTick } from 'vue';
import { text, type Texts } from '../Settings/screens';
import PerLanguage from './PerLanguage.vue';
import type { Editor } from './desk';
import { hostOf, type FooterLink, type Language } from './types';

const props = defineProps<{
    desk: Editor;
    copy: Texts;
    languages: Language[];
    limits: Record<string, number>;
    field: (path: string) => string;
    problemsAt: (start: string) => string[];
    badLanguages: (path: string) => string[];
}>();
const MOST = 8;
const l = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'links.' + key, vars);
const theme = computed(() => props.desk.draft.theme);
const locked = computed(() => !props.desk.open.value);
const links = computed(() => theme.value.links);
const nameOf = (link: FooterLink): string =>
    Object.values(link.label).find((t) => t.trim() !== '') || hostOf(link.url) || l('new');

function change(next: FooterLink[]): void {
    props.desk.set('links', next);
}
function edit(at: number, part: Partial<FooterLink>): void {
    change(links.value.map((link, i) => (i === at ? { ...link, ...part } : link)));
}
function move(at: number, by: number): void {
    const next = [...links.value];
    const [link] = next.splice(at, 1);
    if (link) next.splice(at + by, 0, link);
    change(next);
}
async function add(): Promise<void> {
    change([...links.value, { label: {}, url: 'https://' }]);
    await nextTick();
    document.getElementById(`link-${links.value.length - 1}-${props.languages[0]?.code}`)?.focus();
}
</script>

<template>
    <section class="set-card pad">
        <PerLanguage
            id="copyright"
            :label="field('copyright')"
            :help="
                l('copyright_help', {
                    year: new Date().getFullYear(),
                    company: theme.company_name,
                })
            "
            :languages="languages"
            :values="theme.copyright"
            :most="limits.copyright ?? 160"
            :locked="locked"
            :bad="badLanguages('copyright')"
            @set="(code, value) => desk.set('copyright.' + code, value)"
        />
    </section>
    <section class="set-card pad br-stack">
        <div>
            <h2>{{ l('footer') }}</h2>
            <p class="set-muted">{{ l('footer_note') }}</p>
        </div>
        <p v-if="links.length === 0" class="set-muted">{{ l('none') }}</p>
        <div v-for="(link, at) in links" :key="at" class="br-link" :data-testid="'link-row-' + at">
            <div class="br-langs">
                <label v-for="lang in languages" :key="lang.code">
                    <span class="br-lang">{{ l('name', { language: lang.name }) }}</span>
                    <input
                        :id="`link-${at}-${lang.code}`"
                        :lang="lang.code"
                        :value="link.label[lang.code] ?? ''"
                        :maxlength="limits['links.label'] ?? 60"
                        :readonly="locked"
                        :aria-invalid="
                            badLanguages(`links.${at}.label`).includes(lang.code) || undefined
                        "
                        @input="
                            edit(at, {
                                label: {
                                    ...link.label,
                                    [lang.code]: ($event.target as HTMLInputElement).value,
                                },
                            })
                        "
                    />
                </label>
            </div>
            <div class="br-row">
                <label class="br-url">
                    <span class="br-lang">{{ l('url') }}</span>
                    <input
                        :value="link.url"
                        type="url"
                        inputmode="url"
                        dir="ltr"
                        :readonly="locked"
                        :data-testid="'link-url-' + at"
                        :aria-invalid="problemsAt(`links.${at}.url`).length > 0 || undefined"
                        @input="edit(at, { url: ($event.target as HTMLInputElement).value })"
                    />
                </label>
                <template v-if="!locked">
                    <button
                        type="button"
                        class="set-btn sm"
                        :disabled="at === 0"
                        :aria-label="l('up', { link: nameOf(link) })"
                        @click="move(at, -1)"
                    >
                        ↑
                    </button>
                    <button
                        type="button"
                        class="set-btn sm"
                        :disabled="at === links.length - 1"
                        :aria-label="l('down', { link: nameOf(link) })"
                        @click="move(at, 1)"
                    >
                        ↓
                    </button>
                    <button
                        type="button"
                        class="set-btn sm"
                        :aria-label="l('remove', { link: nameOf(link) })"
                        :data-testid="'link-remove-' + at"
                        @click="change(links.filter((_, i) => i !== at))"
                    >
                        ✕
                    </button>
                </template>
            </div>
            <p
                v-for="problem in problemsAt(`links.${at}.`)"
                :key="problem"
                class="set-bad"
                role="alert"
            >
                {{ problem }}
            </p>
            <p v-if="hostOf(link.url)" class="set-muted" :data-testid="'link-host-' + at">
                {{ l('goes', { host: hostOf(link.url) }) }}
            </p>
        </div>
        <div v-if="!locked" class="set-acts">
            <button
                type="button"
                class="set-btn"
                :disabled="links.length >= MOST"
                data-testid="link-add"
                @click="add"
            >
                {{ l('add') }}
            </button>
            <span v-if="links.length >= MOST" class="set-muted">{{ l('most') }}</span>
        </div>
        <p class="set-muted">{{ l('rule') }}</p>
    </section>
</template>
