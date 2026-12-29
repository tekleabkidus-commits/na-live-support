<script setup lang="ts">
// Repair "sign-in" item 5 (Doc 02 FR-13, Doc 07 SEC-03): "Security" and "Sign
// out" for every staff screen. Sign-out ends the session at the real door
// FIRST, and only after the server said yes empties this device's offline
// store — a sign-out that did not happen deletes nothing. A person with
// replies still waiting to be sent is told before they are deleted.
// (The offline code is loaded only at the click, so admin screens do not
// carry it.)
import { signingOut } from '@/lib/sessionState';
import { ref } from 'vue';
import { useAccountNav } from './accountNav';

withDefaults(defineProps<{ layout?: 'row' | 'column' }>(), { layout: 'row' });

const nav = useAccountNav();
const busy = ref(false);
const failed = ref(false);
/** How many replies wait unsent on this device, while the person is asked. */
const waiting = ref(0);

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}

async function waitingReplies(): Promise<number> {
    try {
        const { readQueue } = await import('@/lib/sendQueue');
        return (await readQueue()).sends.length;
    } catch {
        return 0; // a store that will not open has nothing to warn about
    }
}

async function signOut(confirmed = false): Promise<void> {
    if (busy.value || !nav.value) return;
    busy.value = true;
    failed.value = false;
    try {
        if (!confirmed) {
            waiting.value = await waitingReplies();
            if (waiting.value > 0) return; // the person decides (template below)
        }
        waiting.value = 0;
        signingOut.value = true; // the page must not reload itself meanwhile
        const response = await fetch('/logout', {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken() },
        });
        // 401/419: the session was already over — the person is signed out either way.
        if (response.ok || response.status === 401 || response.status === 419) {
            // SEC-03: nothing of this person's work stays on the device. A store
            // that will not open must not keep the person on this page.
            try {
                const { clearOfflineStore } = await import('@/lib/offline');
                await clearOfflineStore();
            } catch {
                /* the session has ended */
            }
            window.location.assign(nav.value.sign_in_href);
            return;
        }
        failed.value = true;
    } catch {
        failed.value = true;
    } finally {
        busy.value = false;
        signingOut.value = false; // only reached when the person stays on this page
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
            @click="signOut()"
        >
            {{ nav.sign_out }}
        </button>
        <div
            v-if="waiting > 0"
            role="alert"
            data-testid="account-unsent-warning"
            class="flex flex-col gap-2 rounded-md border p-2"
            :style="{ borderColor: 'var(--ds-danger-strong)', color: 'var(--ds-text-primary)' }"
        >
            <p>{{ nav.unsent_warning.replace(':count', String(waiting)) }}</p>
            <div class="flex flex-wrap gap-2">
                <button
                    type="button"
                    data-testid="account-stay"
                    class="inline-flex min-h-8 items-center rounded-md border px-2.5 py-1 font-medium"
                    :style="{ borderColor: 'var(--ds-border)', color: 'var(--ds-text-primary)' }"
                    @click="waiting = 0"
                >
                    {{ nav.stay_signed_in }}
                </button>
                <button
                    type="button"
                    data-testid="account-sign-out-anyway"
                    class="inline-flex min-h-8 items-center rounded-md border px-2.5 py-1 font-medium"
                    :style="{
                        borderColor: 'var(--ds-danger-strong)',
                        color: 'var(--ds-danger-strong)',
                    }"
                    :disabled="busy"
                    @click="signOut(true)"
                >
                    {{ nav.sign_out_anyway }}
                </button>
            </div>
        </div>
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
