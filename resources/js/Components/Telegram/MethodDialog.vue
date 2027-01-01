<script setup lang="ts">
// B6-S01 B01/B05/B06 (FR-05, FR-06): another connection method for a bot that is live. All three
// explanations stay on screen, because they are there to be compared. Nothing is disconnected, and the
// dialog says so first; a typed word is asked for only where connected accounts are handled differently
// from then on (the server asks the same: ModePolicy::needsTypedConfirmation).
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

type Method = 'direct' | 'business' | 'hybrid';
const METHODS: Method[] = ['direct', 'business', 'hybrid'];

const props = defineProps<{
    t: Record<string, string>;
    username: string;
    current: Method;
    connections: number;
    busy: boolean;
    problem: string;
}>();
const emit = defineEmits<{ confirm: [method: Method, confirmed: boolean]; cancel: [] }>();

const chosen = ref<Method>(props.current);
const typed = ref('');
const panel = ref<HTMLElement | null>(null);
const asksWord = computed(
    () =>
        props.connections > 0 &&
        chosen.value !== props.current &&
        (props.current === 'business' || chosen.value === 'direct'),
);
const word = computed(() => props.t['method_word_' + chosen.value] ?? '');
const ready = computed(
    () => chosen.value !== props.current && (!asksWord.value || typed.value.trim() === word.value),
);
const text = (key: string) =>
    (props.t[key] ?? '')
        .replaceAll(':name', props.username)
        .replaceAll(':count', String(props.connections))
        .replaceAll(':word', word.value);

const keeps = computed(() =>
    text(props.connections > 0 ? 'method_keeps_accounts' : 'method_keeps_chats'),
);

const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
onMounted(() =>
    nextTick(() => panel.value?.querySelector<HTMLElement>('input[type=radio]:checked')?.focus()),
);
onBeforeUnmount(() => opener?.focus());

/** Keep Tab inside the open dialog. A group of radios is one stop: its checked one. */
function trapTab(event: KeyboardEvent): void {
    const items = [
        ...(panel.value?.querySelectorAll<HTMLElement>(
            'input[type=radio]:checked, input:not([type=radio]), button:not([disabled])',
        ) ?? []),
    ];
    const edge = event.shiftKey ? items[0] : items[items.length - 1];
    if (document.activeElement !== edge) return;
    event.preventDefault();
    (event.shiftKey ? items[items.length - 1] : items[0])?.focus();
}
</script>

<template>
    <div
        class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto p-4"
        style="background: rgba(0, 0, 0, 0.4)"
        @keydown.esc="emit('cancel')"
        @keydown.tab="trapTab"
    >
        <form
            ref="panel"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tg-method-title"
            data-frame="B06"
            class="m-auto w-full max-w-lg rounded-xl border p-5"
            :style="{
                background: 'var(--ds-panel-bg)',
                borderColor: 'var(--ds-border-strong)',
                color: 'var(--ds-text-primary)',
            }"
            @submit.prevent="ready && !busy && emit('confirm', chosen, asksWord)"
        >
            <h2 id="tg-method-title" class="text-sm font-semibold">{{ text('method_title') }}</h2>
            <p class="mt-2 text-sm">
                <strong class="font-semibold">{{ text('method_keeps') }}</strong>
                {{ keeps }}
            </p>

            <fieldset class="mt-3 space-y-2">
                <legend class="sr-only">{{ text('mode_title') }}</legend>
                <label
                    v-for="method in METHODS"
                    :key="method"
                    :data-method="method"
                    class="flex min-h-[44px] cursor-pointer items-start gap-3 rounded-lg border px-3 py-2"
                    :style="{
                        borderColor: chosen === method ? 'var(--ds-accent)' : 'var(--ds-border)',
                        background:
                            chosen === method ? 'var(--ds-panel-soft)' : 'var(--ds-panel-bg)',
                    }"
                >
                    <input
                        v-model="chosen"
                        type="radio"
                        name="tg-method"
                        :value="method"
                        class="mt-0.5 size-4 flex-none"
                        @change="typed = ''"
                    />
                    <span>
                        <span class="block text-sm font-medium">
                            {{ t['mode_' + method] }}
                            <span
                                v-if="method === current"
                                class="ms-1 text-xs font-normal"
                                :style="{ color: 'var(--ds-text-secondary)' }"
                                >{{ t.method_now }}</span
                            >
                        </span>
                        <span
                            class="mt-0.5 block text-xs"
                            :style="{ color: 'var(--ds-text-secondary)' }"
                            >{{ t['method_help_' + method] }}</span
                        >
                    </span>
                </label>
            </fieldset>

            <div v-if="asksWord" data-testid="method-confirm" class="mt-3">
                <p
                    class="rounded-lg border px-3 py-2 text-sm"
                    :style="{
                        background: 'var(--ds-warn-bg)',
                        borderColor: 'var(--ds-warn-border)',
                    }"
                >
                    {{ text('method_from_now_' + chosen) }}
                </p>
                <label class="mt-3 block text-xs font-medium" for="tg-method-word">{{
                    text('archive_type')
                }}</label>
                <input
                    id="tg-method-word"
                    v-model="typed"
                    autocomplete="off"
                    class="mt-1 min-h-[44px] w-full rounded-lg border px-3 text-sm"
                    :style="{
                        borderColor: 'var(--ds-border-strong)',
                        background: 'var(--ds-panel-bg)',
                        color: 'var(--ds-text-primary)',
                    }"
                />
            </div>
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
                    data-action="method-confirm"
                    :disabled="!ready || busy"
                    class="min-h-[44px] rounded-lg px-4 text-sm font-semibold"
                    :style="
                        ready && !busy
                            ? { background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' }
                            : { background: 'var(--ds-inset-bg)', color: 'var(--ds-text-muted)' }
                    "
                >
                    {{ t.method_save }}
                </button>
            </div>
        </form>
    </div>
</template>
