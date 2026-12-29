<script setup lang="ts">
// Doc 05 FR-09/SEC-04 — the red banner for support accounts that do not work. The server decides
// what is shown and writes the sentence (C-08); this draws it, in the inbox and on the Bots page. An
// account nobody ever accepted is no fault of ours: its line is not red.
export type ConnectionAlert = { id: string; state: string; text: string };

defineProps<{
    alerts: ConnectionAlert[];
    // Only for readers who can open that page (BR-01); empty = no link.
    linkText: string;
}>();
</script>

<template>
    <div role="status" data-testid="connection-alerts">
        <p
            v-for="alert in alerts"
            :key="alert.id"
            :data-connection-alert="alert.state"
            class="border-b border-s-4 px-3 py-2 text-xs font-medium"
            :style="
                alert.state === 'unaccepted'
                    ? {
                          background: 'var(--ds-inset-bg)',
                          borderColor: 'var(--ds-border-strong)',
                          color: 'var(--ds-text-primary)',
                      }
                    : {
                          background: 'var(--ds-danger-bg)',
                          borderColor: 'var(--ds-danger-text)',
                          color: 'var(--ds-danger-text)',
                      }
            "
        >
            {{ alert.text }}
            <a
                v-if="linkText"
                href="/admin/telegram/connections"
                class="underline underline-offset-2"
                >{{ linkText }}</a
            >
        </p>
    </div>
</template>
