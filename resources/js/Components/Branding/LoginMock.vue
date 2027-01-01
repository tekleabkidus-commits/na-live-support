<script setup lang="ts">
// The sign-in page in the look that is being edited: the page's own component (SignInScene) with
// fields that cannot be used (B7-S13 M03).
import { text, type Texts } from '../Settings/screens';
import SignInScene from '../Auth/SignInScene.vue';
import '../../../css/door.css';
import type { Facts, Language } from './types';

const props = defineProps<{
    look: Facts;
    copy: Texts;
    language: string;
    languages: Language[];
}>();
const m = (key: string): string => text(props.copy, 'mock.' + key);
</script>

<template>
    <SignInScene
        still
        :look="look"
        :languages="
            languages
                .filter((l) => ['en', 'am'].includes(l.code))
                .map((l) => ({ code: l.code, label: l.name, pressed: l.code === language }))
        "
        :language-label="m('languages')"
    >
        <b class="lm-h">{{ m('sign_in') }}</b>
        <p v-if="look.login.welcome" class="door-lead">{{ look.login.welcome }}</p>
        <div class="door-form" aria-hidden="true">
            <div>
                <span class="door-label">{{ m('email') }}</span
                ><span class="door-input lm" />
            </div>
            <div>
                <span class="door-label">{{ m('password') }}</span
                ><span class="door-input lm" />
            </div>
            <span class="door-btn">{{ m('sign_in') }}</span>
        </div>
        <span class="door-link">{{ m('forgot') }}</span>
    </SignInScene>
</template>

<style scoped>
.lm-h {
    font-size: 20px;
    font-weight: 600;
}
.lm {
    display: block;
}
</style>
