<script setup lang="ts">
// D04 / F05 (FR-30): force one chat into the expired state. Staging only: on production the server
// refuses it, and this card says so instead of offering a button.
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { fill, when } from './designer';
import { useTelegramAdmin } from './telegramAdmin';

const props = defineProps<{
    staging: boolean;
    readonly: boolean;
    windows: { id: string; ticket: number | null; closes: string | null }[];
    words: Record<string, string>;
}>();

const chosen = ref('');
const { busy, notice, problem, send } = useTelegramAdmin(() => props.words.failed ?? '');
const ready = computed(
    () => props.staging && !props.readonly && chosen.value !== '' && busy.value === '',
);

async function simulate(): Promise<void> {
    const answer = await send('simulate', 'POST', '/admin/telegram/tools/simulate-window-expiry', {
        conversation_id: chosen.value,
    });
    if (!answer) return;
    chosen.value = '';
    notice.value = props.words.simulate_done ?? '';
    router.reload({ only: ['windows'] });
}
</script>

<template>
    <div data-testid="simulate-expiry">
        <h2 class="flex flex-wrap items-center gap-2 text-sm font-semibold">
            {{ words.simulate_title }}
            <span
                class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
                >{{ words.simulate_badge }}</span
            >
        </h2>
        <p class="mt-1 text-xs" :style="{ color: 'var(--ds-text-secondary)' }">
            {{ staging ? words.simulate_body : words.simulate_production }}
        </p>
        <template v-if="staging">
            <p
                v-if="!windows.length"
                class="mt-2 text-xs"
                :style="{ color: 'var(--ds-text-secondary)' }"
            >
                {{ words.simulate_none }}
            </p>
            <select
                v-else
                v-model="chosen"
                :disabled="readonly"
                :aria-label="words.simulate_choose"
                data-testid="simulate-chat"
                class="mt-2 min-h-[44px] w-full rounded-lg border px-3 text-xs"
                :style="{
                    borderColor: 'var(--ds-border-strong)',
                    background: 'var(--ds-panel-bg)',
                    color: 'var(--ds-text-primary)',
                }"
            >
                <option value="">{{ words.simulate_choose }}</option>
                <option v-for="w in windows" :key="w.id" :value="w.id">
                    {{
                        fill(w.ticket === null ? words.simulate_chat : words.simulate_ticket, {
                            number: w.ticket ?? '',
                            when: when(w.closes),
                        })
                    }}
                </option>
            </select>
        </template>
        <button
            type="button"
            data-action="simulate-expiry"
            :disabled="!ready"
            class="mt-2 min-h-[44px] w-full rounded-lg border px-3 text-start text-xs font-medium"
            :style="{
                borderColor: 'var(--ds-border-strong)',
                color: ready ? 'var(--ds-text-primary)' : 'var(--ds-text-muted)',
                background: ready ? 'var(--ds-panel-bg)' : 'var(--ds-inset-bg)',
            }"
            @click="simulate"
        >
            {{ words.simulate_action }}
        </button>
        <p role="status" class="mt-2 text-xs">{{ notice }}</p>
        <p v-if="problem" role="alert" class="text-xs" :style="{ color: 'var(--ds-danger-text)' }">
            {{ problem }}
        </p>
    </div>
</template>
