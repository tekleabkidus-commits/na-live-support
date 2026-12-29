<script setup lang="ts">
// Repair "sign-in" item 5 (Doc 02 FR-13, Doc 07 SEC-03): "Security" and "Sign
// out" for every staff screen. Sign-out first empties this device's offline
// store (clearOfflineStore — loaded only at the click, so admin screens do not
// carry the inbox's offline code), then ends the session at the real door.
import { ref } from 'vue';
import { useAccountNav } from './accountNav';

withDefaults(defineProps<{ layout?: 'row' | 'column' }>(), { layout: 'row' });

const nav = useAccountNav();
const busy = ref(false);
const failed = ref(false);

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}

async function signOut(): Promise<void> {
    if (busy.value || !nav.value) return;
    busy.value = true;
    failed.value = false;
    try {
        // SEC-03: nothing of this person's work stays on the device. A store
        // that will not open must not keep the person signed in.
        try {
            const { clearOfflineStore } = await import('@/lib/offline');
            await clearOfflineStore();
        } catch {
            /* the session still ends below */
        }
        const response = await fetch('/logout', {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken() },
        });
        // 401/419: the session was already over — the person is signed out either way.
        if (response.ok || response.status === 401 || response.status === 419) {
            window.location.assign(nav.value.sign_in_href);
            return;
        }
        failed.value = true;
    } catch {
        failed.value = true;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <nav
        v-if="nav"
        :aria-label="nav.label"
        data-testid="account-links"
        class="flex gap-2 text-xs"
        :class="layout === 'column' ? 'flex-col items-stretch' : 'items-center'"
    >
        <a
            :href="nav.security_href"
            data-testid="account-security"
            class="inline-flex min-h-8 items-center rounded-md border px-2.5 py-1 font-medium"
            :style="{ borderColor: 'var(--ds-border)', color: 'var(--ds-text-primary)' }"
            >{{ nav.security }}</a
        >
        <button
            type="button"
            data-testid="account-sign-out"
            class="inline-flex min-h-8 items-center rounded-md border px-2.5 py-1 font-medium"
            :style="{ borderColor: 'var(--ds-border)', color: 'var(--ds-text-primary)' }"
            :disabled="busy"
            @click="signOut"
        >
            {{ nav.sign_out }}
        </button>
        <p
            v-if="failed"
            role="alert"
            data-testid="account-sign-out-failed"
            :style="{ color: 'var(--ds-danger-strong)' }"
        >
            {{ nav.sign_out_failed }}
        </p>
    </nav>
</template>
