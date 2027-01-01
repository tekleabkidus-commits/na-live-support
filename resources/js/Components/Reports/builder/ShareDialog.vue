<script setup lang="ts">
// B5-H07: who sees the board, and what they will see: counted for the people themselves before anything is shared.
import { computed, onMounted, ref, useId, watch } from 'vue';
import { useDialog } from '../shell/useDialog';
import type { Say } from '../shell/words';
import { call } from './api';
import type { Audience, BoardData, Widget } from './types';

const props = defineProps<{
    sharing: BoardData['sharing'];
    teamIds: string[];
    teams: { id: string; name: string; people: number }[];
    widgets: Widget[];
    dirty: boolean;
    busy: boolean;
    error: string;
    title: (widget: Widget) => string;
    say: Say;
}>();
const emit = defineEmits<{
    share: [sharing: BoardData['sharing'], teamIds: string[]];
    close: [];
}>();

const id = useId();
const box = ref<HTMLElement | null>(null);
useDialog(ref(true), box, () => emit('close'));

const kind = ref(props.sharing);
const picked = ref<string[]>(
    props.teamIds.filter((team) => props.teams.some((one) => one.id === team)),
);
const audience = ref<Audience | null>(null);
const counting = ref(false);
let stop: AbortController | null = null;

async function reckon(): Promise<void> {
    stop?.abort();
    audience.value = null;
    if (kind.value === 'private' || (kind.value === 'team' && picked.value.length === 0)) return;
    const mine = (stop = new AbortController());
    counting.value = true;
    try {
        const answer = await call<{ audience: Audience }>(
            'POST',
            '/reports/dashboards/audience',
            { sharing: kind.value, team_ids: picked.value, widgets: props.widgets },
            mine.signal,
        );
        if (answer.ok) audience.value = answer.data.audience;
    } catch {
        return; // a newer question took its place
    } finally {
        if (stop === mine) counting.value = false;
    }
}
watch([kind, picked], () => void reckon());
onMounted(reckon);

const health = computed(() => {
    const seen = audience.value;
    if (!seen) return [];
    if (seen.people === 0) return [props.say('health.nobody')];
    const lines: string[] = [];
    if (seen.shut_out)
        lines.push(
            props.say(seen.shut_out === 1 ? 'health.shut_out_one' : 'health.shut_out', {
                count: seen.shut_out,
                people: seen.people,
            }),
        );
    if (seen.partly) {
        const names = seen.widgets
            .map((one) => props.widgets.find((widget) => widget.id === one.id))
            .flatMap((widget) => (widget ? [`“${props.title(widget)}”`] : []));
        lines.push(
            `${props.say(seen.partly === 1 ? 'health.partly_one' : 'health.partly', { count: seen.partly, people: seen.people })} ${names.join(', ')}`,
        );
    }
    return lines.length ? lines : [props.say('health.fine', { people: seen.people })];
});
const ready = computed(
    () => !props.dirty && !props.busy && (kind.value !== 'team' || picked.value.length > 0),
);
</script>

<template>
    <Teleport to="body">
        <div class="rp-veil rb-center" @click.self="emit('close')">
            <div
                ref="box"
                class="rb-dialog"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="`${id}-t`"
                tabindex="-1"
                data-testid="share-dialog"
            >
                <header class="rb-dialog-h">
                    <h2 :id="`${id}-t`">{{ say('share.title') }}</h2>
                    <button
                        type="button"
                        class="rp-x"
                        :aria-label="say('share.cancel')"
                        @click="emit('close')"
                    >
                        <span aria-hidden="true">✕</span>
                    </button>
                </header>
                <fieldset class="rb-choices">
                    <legend class="sr-only">{{ say('share.title') }}</legend>
                    <label :class="{ on: kind === 'private' }">
                        <input
                            v-model="kind"
                            type="radio"
                            value="private"
                            data-testid="share-private"
                        />
                        {{ say('share.private') }}
                    </label>
                    <label :class="{ on: kind === 'team' }">
                        <input v-model="kind" type="radio" value="team" data-testid="share-team" />
                        {{ say('share.team') }}
                    </label>
                    <div v-if="kind === 'team'" class="rb-teams">
                        <p v-if="teams.length === 0" class="rb-hint">{{ say('share.no_teams') }}</p>
                        <label v-for="team in teams" :key="team.id">
                            <input v-model="picked" type="checkbox" :value="team.id" />
                            <span>{{ team.name }}</span>
                            <em>{{
                                team.people === 1
                                    ? say('share.people_one')
                                    : say('share.people', { count: team.people })
                            }}</em>
                        </label>
                        <p v-if="teams.length && picked.length === 0" class="rb-hint">
                            {{ say('share.pick_team') }}
                        </p>
                    </div>
                    <label :class="{ on: kind === 'tenant' }">
                        <input
                            v-model="kind"
                            type="radio"
                            value="tenant"
                            data-testid="share-tenant"
                        />
                        {{ say('share.tenant') }}
                    </label>
                </fieldset>
                <div v-if="kind !== 'private'" class="rb-what" aria-live="polite">
                    <strong>{{ say('share.what') }}</strong>
                    <p>{{ say('share.recompute') }}</p>
                    <p v-if="counting">{{ say('share.reckoning') }}</p>
                    <p v-for="line in health" v-else :key="line" data-testid="share-health">
                        {{ line }}
                    </p>
                </div>
                <p v-if="dirty" class="rb-error" role="status">{{ say('share.dirty') }}</p>
                <p v-if="error" class="rb-error" role="alert">{{ error }}</p>
                <footer class="rb-ask-b">
                    <button type="button" class="rp-btn" @click="emit('close')">
                        {{ say('share.cancel') }}
                    </button>
                    <button
                        type="button"
                        class="rp-btn p"
                        :disabled="!ready"
                        data-testid="share-apply"
                        @click="emit('share', kind, kind === 'team' ? picked : [])"
                    >
                        {{ say(kind === 'private' ? 'share.apply_private' : 'share.apply') }}
                    </button>
                </footer>
            </div>
        </div>
    </Teleport>
</template>
