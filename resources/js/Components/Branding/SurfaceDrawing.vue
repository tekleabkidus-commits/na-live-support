<script setup lang="ts">
// Doc 16 FR-02, AC-02 (B7-S17, B7-S20): one place where the look shows, small, drawn from the values it is
// given. The wall of the draft and the history draw with the same hand, so they cannot disagree.
import { text, type Texts } from '../Settings/screens';
import ChromeMock from './ChromeMock.vue';
import FooterMock from './FooterMock.vue';
import LoginMock from './LoginMock.vue';
import type { Facts, Language } from './types';

const props = defineProps<{
    surface: string;
    look: Facts;
    /** The colors a web chat and an email take straight from the look. */
    color: string;
    address?: string;
    legal?: string;
    note?: string;
    copy: Texts;
    languages: Language[];
    language: string;
}>();
const m = (key: string): string => text(props.copy, 'mock.' + key);
</script>

<template>
    <div v-if="surface === 'login'" class="shrink">
        <LoginMock :look="look" :copy="copy" :language="language" :languages="languages" />
    </div>
    <ChromeMock v-else-if="surface === 'chrome'" small :look="look" :copy="copy" />
    <div v-else-if="surface === 'emails'" class="br-mailmock">
        <b>{{ look.product }}</b
        ><i /><i /><span class="btn">{{ m('open_mail') }}</span>
        <FooterMock :look="look" :address="address ?? ''" :legal="legal ?? ''" :color="color" />
    </div>
    <div v-else-if="surface === 'errors'" class="br-404">
        <b>404</b><span>{{ m('not_found') }}</span
        ><span class="btn">{{ m('back') }}</span>
    </div>
    <div v-else-if="surface === 'widget'" class="br-chat">
        <span v-for="l in look.links" :key="l.url">{{ l.label }}</span
        ><i :style="{ background: color }">●●●</i>
    </div>
    <div v-else-if="surface === 'assistant'" class="br-ai">✦ {{ m('assistant') }}</div>
    <div v-else-if="surface === 'documents'" class="br-doc">
        <b>{{ look.product }}</b
        ><i /><i /><i /><small>{{ look.copyright }}</small>
    </div>
    <div v-else class="br-count">{{ note }}</div>
</template>
