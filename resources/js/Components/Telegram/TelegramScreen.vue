<script setup lang="ts">
// Doc 05 §8 — the frame the two working Telegram screens share: the Backoffice shell, the
// tabs between them, and the one place an answer is announced. Reply window, Menu,
// Templates and Health get no tab yet: they still have buttons that do nothing
// (owner ruling; listed in docs/BUILD-STATUS.md).
import BackofficeShell from '../Backoffice/BackofficeShell.vue';

defineProps<{
    nav: Record<string, string>;
    title: string;
    subtitle: string;
    tabs: { key: string; href: string; label: string; active: boolean }[];
    notice: string;
    problem: string;
}>();
</script>

<template>
    <BackofficeShell :t="nav" active="telegram" :title="title" width="full">
        <template #sub>{{ subtitle }}</template>
        <div class="px-[18px] pb-8 pt-3">
            <div class="flex flex-wrap gap-2" data-testid="telegram-tabs">
                <a
                    v-for="tab in tabs"
                    :key="tab.key"
                    :href="tab.href"
                    :data-testid="`telegram-tab-${tab.key}`"
                    :aria-current="tab.active ? 'page' : undefined"
                    class="inline-flex min-h-[44px] items-center rounded-lg border px-4 text-sm font-medium"
                    :style="
                        tab.active
                            ? {
                                  background: 'var(--ds-accent)',
                                  color: 'var(--ds-accent-contrast)',
                                  borderColor: 'var(--ds-accent)',
                              }
                            : {
                                  background: 'var(--ds-panel-bg)',
                                  color: 'var(--ds-text-primary)',
                                  borderColor: 'var(--ds-border-strong)',
                              }
                    "
                    >{{ tab.label }}</a
                >
            </div>
            <div role="status" data-testid="telegram-notice">
                <div
                    v-if="notice"
                    class="mt-4 rounded-lg border px-4 py-3 text-sm"
                    :style="{
                        background: 'var(--ds-success-bg)',
                        borderColor: 'var(--ds-success-text)',
                        color: 'var(--ds-text-primary)',
                    }"
                >
                    {{ notice }}
                    <slot name="notice-more" />
                </div>
            </div>
            <div
                v-if="problem"
                role="alert"
                data-testid="telegram-problem"
                class="mt-4 rounded-lg border px-4 py-3 text-sm"
                :style="{
                    background: 'var(--ds-danger-bg)',
                    borderColor: 'var(--ds-danger-border)',
                    color: 'var(--ds-text-primary)',
                }"
            >
                {{ problem }}
            </div>
            <slot />
        </div>
    </BackofficeShell>
</template>
