<script setup lang="ts">
// The ground every page before the sign-in stands on (Doc 16 FR-01, §9; B7-S01, B7-S13): the
// company's background, its logo, the card, the languages and the footer. The branding editor
// draws its preview with this same component, so what an admin sees there is what ships.
//
// The languages and the footer stand directly on the background. On a picture they are white and
// ImageContrast (app/Domain/Branding/Checks) measures the picture at the places they have here: a
// change of their place is a change there too.
import { computed } from 'vue';
import '../../../css/door.css';
import BrandMark from '../Branding/BrandMark.vue';
import type { Facts } from '../Branding/types';

const props = withDefaults(
    defineProps<{
        look: Facts | null;
        languages?: { code: string; label: string; pressed: boolean }[];
        languageLabel?: string;
        /** Inside the editor: drawn, and nothing in it can be pressed. */
        still?: boolean;
    }>(),
    { languages: () => [], languageLabel: '', still: false },
);
const emit = defineEmits<{ language: [string] }>();

const picture = computed(() => props.look?.login.image ?? null);
const ground = computed(() =>
    picture.value
        ? {
              backgroundImage: `linear-gradient(rgb(0 0 0 / ${props.look?.login.scrim ?? 0}%), rgb(0 0 0 / ${props.look?.login.scrim ?? 0}%)), url("${picture.value}")`,
          }
        : { '--door-ground': props.look?.login.color ?? '' },
);
</script>

<template>
    <component
        :is="still ? 'div' : 'main'"
        class="door"
        :class="{ pic: picture, still }"
        :style="ground"
    >
        <div class="door-mid">
            <div class="door-card" data-testid="auth-card">
                <BrandMark v-if="look" class="door-mark" :look="look" :height="34" :still="still" />
                <slot />
            </div>
        </div>
        <nav
            v-if="languages.length"
            class="door-langs"
            :aria-label="languageLabel"
            data-testid="language-switcher"
        >
            <button
                v-for="l in languages"
                :key="l.code"
                type="button"
                :data-testid="'lang-' + l.code"
                :aria-pressed="l.pressed"
                :tabindex="still ? -1 : undefined"
                @click="emit('language', l.code)"
            >
                {{ l.label }}
            </button>
        </nav>
        <footer class="door-foot">
            <template v-if="look">
                <span>{{ look.copyright }}</span>
                <a
                    v-for="link in look.links"
                    :key="link.url"
                    :href="still ? undefined : link.url"
                    rel="noopener"
                    >{{ link.label }}</a
                >
            </template>
        </footer>
    </component>
</template>

<style>
.door {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    align-items: center;
    background: var(--door-ground, var(--ds-page-bg)) center / cover no-repeat;
    color: var(--ds-text-primary);
    font-size: 14px;
    line-height: 1.5;
}
/* The chosen color is a light ground. At night the platform's own dark page stands there. */
[data-theme='dark'] .door:not(.pic),
.door[data-theme='dark']:not(.pic) {
    background-color: var(--ds-page-bg);
}
.door.still {
    min-height: 100%;
}
.door-mid {
    flex: 1;
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px 16px;
}
.door-card {
    width: 100%;
    max-width: 420px;
    padding: 28px;
    border-radius: 14px;
    border: 1px solid var(--ds-border);
    background: var(--ds-panel-bg);
    box-shadow: 0 1px 2px rgb(0 0 0 / 6%);
}
.door-mark.bm {
    display: flex;
    margin-block-end: 18px;
    max-width: 100%;
}
.door-mark .bm-t {
    font-size: 17px;
    white-space: normal;
    overflow-wrap: anywhere;
}
.door h1 {
    margin: 0;
    font-size: 20px;
    font-weight: 600;
    line-height: 1.35;
}
.door-langs {
    display: flex;
    gap: 6px;
    margin-block-end: 14px;
}
.door-langs button {
    min-width: 44px;
    min-height: 44px;
    padding: 0 14px;
    border: 0;
    border-radius: 8px;
    background: none;
    color: inherit;
    font: inherit;
    cursor: pointer;
}
.door-langs button[aria-pressed='true'] {
    font-weight: 650;
    text-decoration: underline;
    text-underline-offset: 5px;
    text-decoration-thickness: 2px;
}
.door-foot {
    width: 100%;
    min-height: 56px;
    padding: 10px 16px 14px;
    display: flex;
    flex-wrap: wrap;
    gap: 4px 16px;
    align-items: center;
    justify-content: center;
    text-align: center;
    font-size: 12px;
}
.door-foot > * {
    max-width: 100%;
    overflow-wrap: anywhere;
}
.door-foot a {
    color: inherit;
    text-decoration: underline;
    text-underline-offset: 2px;
    padding: 6px 0;
}
.door.pic {
    color: #fff;
}
.door.pic .door-card {
    color: var(--ds-text-primary);
}
.door :focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 2px;
}
.door.pic .door-langs :focus-visible,
.door.pic .door-foot :focus-visible {
    outline-color: #fff;
}
</style>
