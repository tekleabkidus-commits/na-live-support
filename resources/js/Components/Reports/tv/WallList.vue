<script setup lang="ts">
// The walls somebody has opened: which are on, how long their link still works, and the way to end one.
import { ref } from 'vue';
import ConfirmBox from '../builder/ConfirmBox.vue';
import { call, sentence } from '../builder/api';
import type { Wall } from '../builder/types';
import { formatDay } from '../format';
import type { Say } from '../shell/words';

const props = defineProps<{
    walls: Wall[];
    boards?: Record<string, string>;
    timezone: string;
    say: Say;
}>();
const emit = defineEmits<{ ended: [id: string] }>();

const asking = ref<Wall | null>(null);
const busy = ref(false);
const error = ref('');

const day = (iso: string): string =>
    formatDay(
        new Intl.DateTimeFormat('en-CA', {
            timeZone: props.timezone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        }).format(new Date(iso)),
    );

async function end(): Promise<void> {
    if (!asking.value) return;
    busy.value = true;
    error.value = '';
    const answer = await call('DELETE', `/reports/walls/${asking.value.id}`);
    busy.value = false;
    if (!answer.ok && answer.refusal.status !== 404) {
        error.value = sentence(
            answer.refusal,
            props.say('list.failed'),
            props.say('list.signed_out'),
        );
        return;
    }
    const { id } = asking.value;
    asking.value = null;
    emit('ended', id);
}
</script>

<template>
    <p v-if="walls.length === 0" class="rb-hint" data-testid="walls-none">
        {{ say('walls.none') }}
    </p>
    <ul v-else class="rb-walls" data-testid="walls">
        <li v-for="wall in walls" :key="wall.id" :data-wall="wall.id">
            <span class="rb-wall-n">
                <strong>{{ wall.label }}</strong>
                <span v-if="boards">{{
                    wall.dashboard_id === null
                        ? say('walls.floor')
                        : (boards[wall.dashboard_id] ?? '')
                }}</span>
                <span v-if="!wall.mine">{{ say('walls.by', { name: wall.by }) }}</span>
            </span>
            <span v-if="wall.on_air" class="rb-badge is-good"
                ><span aria-hidden="true">●</span> {{ say('walls.on_air') }}</span
            >
            <span v-else class="rb-hint">{{
                wall.last_seen_at
                    ? say('walls.seen', { when: day(wall.last_seen_at) })
                    : say('walls.not_seen')
            }}</span>
            <span class="rb-hint">{{ say('walls.ends', { when: day(wall.expires_at) }) }}</span>
            <button type="button" class="rp-btn" data-testid="wall-end" @click="asking = wall">
                {{ say('walls.revoke') }}
            </button>
        </li>
    </ul>
    <ConfirmBox
        v-if="asking"
        :title="say('ask.revoke_title', { name: asking.label })"
        :text="say('ask.revoke_text')"
        :verb="say('ask.revoke')"
        :cancel="say('ask.cancel')"
        :badge="say('ask.others')"
        :busy="busy"
        :error="error"
        @yes="end"
        @no="asking = null"
    />
</template>
