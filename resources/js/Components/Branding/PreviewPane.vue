<script setup lang="ts">
// The right pane of the editor (B7-S10 J04): the only place on this page in the company's colors. It
// changes with the part that is edited, so a color and an email are never judged by the same picture.
import { computed, ref } from 'vue';
import { text, type Texts } from '../Settings/screens';
import ChromeMock from './ChromeMock.vue';
import FooterMock from './FooterMock.vue';
import LoginMock from './LoginMock.vue';
import type { Draft, Language } from './types';

const props = defineProps<{
    draft: Draft;
    show: 'login' | 'chrome' | 'footer';
    copy: Texts;
    languages: Language[];
    first: string;
}>();
const p = (key: string): string => text(props.copy, 'pane.' + key);
const mode = ref<'light' | 'dark'>('light');
const language = ref(props.first);
const look = computed(() => props.draft.facts[language.value]);
const style = computed(() => ({
    ...props.draft.tokens.light,
    ...(mode.value === 'dark' ? props.draft.tokens.dark : {}),
    fontFamily: props.draft.tokens.font,
}));
const said = (texts: Record<string, string>): string => texts[language.value] ?? texts.en ?? '';
</script>

<template>
    <aside class="br-pane" :aria-label="p('title')" data-testid="preview-pane">
        <div class="br-pane-h">
            <b>{{ p('title') }}</b> <span class="set-muted">{{ p(show) }}</span>
            <span v-if="show !== 'footer'" class="br-seg" role="group" :aria-label="p('mode')">
                <button
                    v-for="m in ['light', 'dark'] as const"
                    :key="m"
                    type="button"
                    :aria-pressed="mode === m"
                    :data-testid="'pane-' + m"
                    @click="mode = m"
                >
                    {{ p(m) }}
                </button>
            </span>
            <span class="br-seg" role="group" :aria-label="p('language')">
                <button
                    v-for="l in languages"
                    :key="l.code"
                    type="button"
                    :aria-pressed="language === l.code"
                    :lang="l.code"
                    @click="language = l.code"
                >
                    {{ l.name }}
                </button>
            </span>
        </div>
        <div v-if="look" class="br-stage" :data-theme="mode" :style="style" :lang="language">
            <LoginMock
                v-if="show === 'login'"
                :look="look"
                :copy="copy"
                :language="language"
                :languages="languages"
            />
            <ChromeMock v-else-if="show === 'chrome'" :look="look" :copy="copy" />
            <FooterMock
                v-else
                :look="look"
                :address="said(draft.theme.email.address)"
                :legal="said(draft.theme.email.legal)"
                :color="draft.theme.colors.primary"
            />
        </div>
        <p class="set-muted">
            {{ show === 'login' ? p('login_note') + ' ' : '' }}{{ text(copy, 'editor_note') }}
        </p>
    </aside>
</template>
