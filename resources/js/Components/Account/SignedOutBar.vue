<script setup lang="ts">
// Repair "sign-in" item 7 (Doc 07 FR-29's honesty rule applied to the session):
// when the server has stopped answering because the session ended, the page
// says so — once — instead of silently showing old lists. The sign-in link
// opens in a new tab, so whatever the agent typed stays where it is.
import { signedOut } from '@/lib/sessionState';
import { useAccountNav } from './accountNav';

const nav = useAccountNav();
</script>

<template>
    <div
        v-if="signedOut && nav"
        role="alert"
        data-testid="signed-out-bar"
        class="flex flex-none flex-wrap items-center gap-x-3 gap-y-1 border-b px-4 py-2 text-sm font-semibold"
        :style="{
            background: 'var(--ds-danger-strong)',
            color: 'var(--ds-accent-contrast)',
            borderColor: 'var(--ds-border-strong)',
        }"
    >
        <span>{{ nav.signed_out }}</span>
        <a
            :href="nav.sign_in_href"
            target="_blank"
            rel="noopener"
            class="underline"
            data-testid="signed-out-sign-in"
            >{{ nav.sign_in_again }}</a
        >
        <span class="text-xs font-normal">{{ nav.signed_out_hint }}</span>
    </div>
</template>
