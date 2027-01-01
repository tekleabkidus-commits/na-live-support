<script setup lang="ts">
// B12-S02: every version of an edited message, the newest first, each with its time. Read only; the server has
// already checked the permission and written down who looked (BR-03).
import { computed } from 'vue';

const props = defineProps<{
    current: string;
    sentAt: string;
    revisions: { body: string | null; edited_at: string }[]; // oldest first; edited_at = when it was replaced
    t: Record<string, string>;
}>();

const time = (stamp: string): string =>
    stamp === ''
        ? ''
        : new Date(stamp).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
const line = (key: string, stamp: string): string =>
    (props.t[key] ?? '').replace(':time', time(stamp));
const versions = computed(() =>
    props.revisions
        .map((revision, index) => ({
            body: revision.body ?? '',
            title: index === 0 ? props.t.version_original : props.t.version_earlier,
            when:
                index === 0
                    ? line('version_sent', props.sentAt)
                    : line('version_edited', props.revisions[index - 1]?.edited_at ?? ''),
        }))
        .reverse(),
);
</script>

<template>
    <ul class="space-y-2">
        <li
            data-role="revision-current"
            class="rounded border p-2 text-xs"
            :style="{ borderColor: 'var(--ds-border-strong)', color: 'var(--ds-text-primary)' }"
        >
            <p class="text-[10px]" :style="{ color: 'var(--ds-text-muted)' }">
                <strong>{{ t.version_current }}</strong> ·
                {{ line('version_edited', revisions[revisions.length - 1]?.edited_at ?? '') }}
            </p>
            <p class="whitespace-pre-wrap break-words">{{ current }}</p>
        </li>
        <li
            v-for="(version, index) in versions"
            :key="index"
            data-role="revision"
            class="rounded border p-2 text-xs"
            :style="{ borderColor: 'var(--ds-border-soft)', color: 'var(--ds-text-secondary)' }"
        >
            <p class="text-[10px]" :style="{ color: 'var(--ds-text-muted)' }">
                <strong>{{ version.title }}</strong> · {{ version.when }}
            </p>
            <p class="whitespace-pre-wrap break-words">{{ version.body }}</p>
        </li>
    </ul>
    <p class="mt-2 text-[11px]" :style="{ color: 'var(--ds-text-muted)' }">
        {{ t.history_note }}
    </p>
</template>
