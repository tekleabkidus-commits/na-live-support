<script setup lang="ts">
// SEC-04: a new wall screen. The link is shown once, here; whoever wants it again makes a new one.
import { ref } from 'vue';
import { call, sentence } from '../builder/api';
import type { Wall } from '../builder/types';
import type { Say } from '../shell/words';

const props = defineProps<{ dashboardId: string | null; life: number[]; say: Say }>();
const emit = defineEmits<{ opened: [walls: Wall[]] }>();

const label = ref('');
const days = ref(props.life.includes(30) ? 30 : (props.life[0] ?? 7));
const busy = ref(false);
const error = ref('');
const link = ref<{ url: string; label: string } | null>(null);
const copied = ref(false);

async function open(): Promise<void> {
    busy.value = true;
    error.value = '';
    const answer = await call<{ url: string; screens: Wall[] }>('POST', '/reports/walls', {
        dashboard_id: props.dashboardId,
        label: label.value,
        days: days.value,
    });
    busy.value = false;
    if (!answer.ok) {
        error.value = sentence(
            answer.refusal,
            props.say('list.failed'),
            props.say('list.signed_out'),
        );
        return;
    }
    link.value = { url: answer.data.url, label: label.value };
    copied.value = false;
    label.value = '';
    emit('opened', answer.data.screens);
}
async function copy(): Promise<void> {
    try {
        await navigator.clipboard.writeText(link.value?.url ?? '');
        copied.value = true;
    } catch {
        document.querySelector<HTMLInputElement>('[data-testid="wall-url"]')?.select();
    }
}
</script>

<template>
    <div class="rb-maker">
        <div v-if="link" class="rb-link" role="status" data-testid="wall-link">
            <strong>{{ say('walls.opened', { name: link.label }) }}</strong>
            <p>{{ say('walls.once') }}</p>
            <div class="rb-row">
                <input
                    type="text"
                    readonly
                    :value="link.url"
                    :aria-label="say('walls.opened', { name: link.label })"
                    data-testid="wall-url"
                    @focus="($event.target as HTMLInputElement).select()"
                />
                <button type="button" class="rp-btn p" @click="copy">
                    {{ say(copied ? 'walls.copied' : 'walls.copy') }}
                </button>
            </div>
            <p class="rb-hint">{{ say('walls.secret') }}</p>
            <button type="button" class="rp-link" @click="link = null">
                {{ say('walls.close') }}
            </button>
        </div>
        <form v-else @submit.prevent="open">
            <label class="rb-field">
                <span class="rb-label">{{ say('walls.label') }}</span>
                <input
                    v-model="label"
                    type="text"
                    maxlength="80"
                    required
                    :placeholder="say('walls.label_hint')"
                    data-testid="wall-label"
                />
            </label>
            <label class="rb-field">
                <span class="rb-label">{{ say('walls.days') }}</span>
                <select v-model="days" data-testid="wall-days">
                    <option v-for="count in life" :key="count" :value="count">
                        {{ count === 1 ? say('walls.days_one') : say('walls.days_n', { count }) }}
                    </option>
                </select>
            </label>
            <button
                type="submit"
                class="rp-btn p"
                :disabled="busy || label.trim() === ''"
                data-testid="wall-open"
            >
                {{ say('walls.open') }}
            </button>
            <p v-if="error" class="rb-error" role="alert">{{ error }}</p>
        </form>
    </div>
</template>
