<script setup lang="ts">
// B6-S01 A05/A06 (FR-04): archive a bot. With support accounts still connected the admin
// must acknowledge, in a tick box and in a typed word, that they are disconnected too.
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps<{
    t: Record<string, string>;
    username: string;
    connections: number;
    busy: boolean;
    problem: string;
}>();
const emit = defineEmits<{ confirm: [cascade: boolean]; cancel: [] }>();

const acknowledged = ref(false);
const typed = ref('');
const panel = ref<HTMLElement | null>(null);
const cascade = computed(() => props.connections > 0);
const ready = computed(
    () => !cascade.value || (acknowledged.value && typed.value.trim() === props.t.archive_word),
);
const text = (key: string) =>
    (props.t[key] ?? '')
        .replaceAll(':name', props.username)
        .replaceAll(':count', String(props.connections))
        .replaceAll(':word', props.t.archive_word ?? '');

const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
onMounted(() =>
    nextTick(() => panel.value?.querySelector<HTMLElement>('input, [data-action=cancel]')?.focus()),
);
onBeforeUnmount(() => opener?.focus());

/** Keep Tab inside the open dialog. */
function trapTab(event: KeyboardEvent): void {
    const items = [
        ...(panel.value?.querySelectorAll<HTMLElement>('input, button:not([disabled])') ?? []),
    ];
    const edge = event.shiftKey ? items[0] : items[items.length - 1];
    if (document.activeElement !== edge) return;
    event.preventDefault();
    (event.shiftKey ? items[items.length - 1] : items[0])?.focus();
}
</script>

<template>
    <div
        class="fixed inset-0 z-50 flex items-center justify-center p-4"
        style="background: rgba(0, 0, 0, 0.4)"
        @keydown.esc="emit('cancel')"
        @keydown.tab="trapTab"
    >
        <form
            ref="panel"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tg-archive-title"
            data-frame="A06"
            class="w-full max-w-md rounded-xl border p-5"
            :style="{
                background: 'var(--ds-panel-bg)',
                borderColor: 'var(--ds-border-strong)',
                color: 'var(--ds-text-primary)',
            }"
            @submit.prevent="ready && emit('confirm', cascade)"
        >
            <h2 id="tg-archive-title" class="text-sm font-semibold">{{ text('archive_title') }}</h2>
            <p class="mt-2 text-sm">{{ text('archive_body') }}</p>
            <template v-if="cascade">
                <p
                    class="mt-3 rounded-lg border px-3 py-2 text-sm"
                    :style="{
                        background: 'var(--ds-warn-bg)',
                        borderColor: 'var(--ds-warn-border)',
                    }"
                >
                    {{ text('archive_accounts') }}
                </p>
                <label class="mt-3 flex min-h-[44px] items-center gap-2 text-sm">
                    <input v-model="acknowledged" type="checkbox" class="size-4 flex-none" />
                    {{ text('archive_ack') }}
                </label>
                <label class="mt-2 block text-xs font-medium" for="tg-archive-word">{{
                    text('archive_type')
                }}</label>
                <input
                    id="tg-archive-word"
                    v-model="typed"
                    autocomplete="off"
                    class="mt-1 min-h-[44px] w-full rounded-lg border px-3 text-sm"
                    :style="{
                        borderColor: 'var(--ds-border-strong)',
                        background: 'var(--ds-panel-bg)',
                        color: 'var(--ds-text-primary)',
                    }"
                />
            </template>
            <p
                v-if="problem"
                role="alert"
                class="mt-3 text-sm"
                :style="{ color: 'var(--ds-danger-text)' }"
            >
                {{ problem }}
            </p>
            <div class="mt-4 flex flex-wrap justify-end gap-2">
                <button
                    type="button"
                    data-action="cancel"
                    class="min-h-[44px] rounded-lg border px-4 text-sm font-medium"
                    :style="{ borderColor: 'var(--ds-border-strong)' }"
                    @click="emit('cancel')"
                >
                    {{ t.cancel }}
                </button>
                <button
                    type="submit"
                    data-action="archive-confirm"
                    :disabled="!ready || busy"
                    class="min-h-[44px] rounded-lg px-4 text-sm font-semibold"
                    :style="
                        ready && !busy
                            ? {
                                  background: 'var(--ds-danger-strong)',
                                  color: 'var(--ds-accent-contrast)',
                              }
                            : { background: 'var(--ds-inset-bg)', color: 'var(--ds-text-muted)' }
                    "
                >
                    {{ t.archive }}
                </button>
            </div>
        </form>
    </div>
</template>
