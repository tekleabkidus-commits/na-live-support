<script setup lang="ts">
// The brand card of the auth screens (Doc 02 §8, §9, §14) on the ground of Doc 16. §8's two fixtures
// are here, so no page can forget one: the way out for a forgotten password and the language
// switcher. All strings arrive as props (N-03).
//
// The switcher writes the plain `locale` cookie ApplyUserLocale's guest hop
// reads (exactly en|am server-side; the client offers only those two), then
// reloads — copy is translated server-side, so a locale change is a re-render
// by construction, not a client-side dictionary swap.
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import SignInScene from './SignInScene.vue';
import type { Brand } from '../Branding/types';

const props = defineProps<{
    locale?: string;
    copy?: {
        forgot: string;
        languageLabel: string;
        langEnglish: string;
        langAmharic: string;
    };
}>();
const page = usePage<{ brand: Brand | null; language_names?: Record<string, string> }>();
const locale = computed(() => props.locale ?? document.documentElement.lang);
const languages = computed(() =>
    (['en', 'am'] as const).map((code) => ({
        code,
        label:
            (code === 'en' ? props.copy?.langEnglish : props.copy?.langAmharic) ??
            page.props.language_names?.[code] ??
            code,
        pressed: locale.value === code,
    })),
);

function switchLocale(target: string): void {
    if (target === locale.value) {
        return;
    }
    document.cookie = `locale=${target}; path=/; max-age=31536000; secure; samesite=lax`;
    window.location.reload();
}
</script>

<template>
    <SignInScene
        :look="page.props.brand"
        :languages="languages"
        :language-label="copy?.languageLabel"
        @language="switchLocale"
    >
        <slot :welcome="page.props.brand?.login.welcome ?? ''" />
        <a v-if="copy" href="/forgot-password" data-testid="forgot-link" class="door-link">{{
            copy.forgot
        }}</a>
    </SignInScene>
</template>
