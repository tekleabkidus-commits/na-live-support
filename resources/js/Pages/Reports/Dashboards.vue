<script setup lang="ts">
// Doc 15 FR-13, EC-05: a person's own dashboards, those shared with them, and the walls. For an own shared board the page
// says how many of the people it is shared with cannot see it, or not all of it.
import { computed, nextTick, onMounted, ref } from 'vue';
import ConfirmBox from '../../Components/Reports/builder/ConfirmBox.vue';
import '../../Components/Reports/builder/builder.css';
import { call, sentence, type Refusal } from '../../Components/Reports/builder/api';
import type { Audience, Wall } from '../../Components/Reports/builder/types';
import { formatDay } from '../../Components/Reports/format';
import ReportShell from '../../Components/Reports/shell/ReportShell.vue';
import { sayer, type Copy } from '../../Components/Reports/shell/words';
import WallList from '../../Components/Reports/tv/WallList.vue';
import WallMaker from '../../Components/Reports/tv/WallMaker.vue';

interface Card {
    id: string;
    name: string;
    mine: boolean;
    owner: string;
    sharing: 'private' | 'team' | 'tenant';
    teams: string[];
    types: string[];
    updated_at: string;
    shareHealth: Audience | null;
}
const props = defineProps<{
    copy: Copy;
    pages: Copy;
    can: Record<string, boolean>;
    timezone: string;
    boards: Card[];
    starters: { key: string; name: string; text: string }[];
    screens: Wall[];
    tvLife: number[];
}>();
const say = sayer(props.copy);
const may = (key: string): boolean => props.can[key] === true;

const boards = ref(props.boards);
const walls = ref(props.screens);
const mine = computed(() => boards.value.filter((one) => one.mine));
const others = computed(() => boards.value.filter((one) => !one.mine));
const names = computed(() => Object.fromEntries(boards.value.map((one) => [one.id, one.name])));

const day = (iso: string): string =>
    formatDay(
        new Intl.DateTimeFormat('en-CA', {
            timeZone: props.timezone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        }).format(new Date(iso)),
    );
const count = (one: Card): string =>
    one.types.length === 1
        ? say('list.widgets_one')
        : say('list.widgets', { count: one.types.length });
function sharing(one: Card): string {
    if (one.sharing !== 'team') return say(`sharing.${one.sharing}`);
    return one.teams.length
        ? say('sharing.team', { teams: one.teams.join(', ') })
        : say('sharing.team_none');
}
function warnings(one: Card): string[] {
    const seen = one.shareHealth;
    if (!seen) return [];
    return (['shut_out', 'partly'] as const).flatMap((kind) =>
        seen[kind] === 0
            ? []
            : [
                  say(seen[kind] === 1 ? `health.${kind}_one` : `health.${kind}`, {
                      count: seen[kind],
                      people: seen.people,
                  }),
              ],
    );
}

const busy = ref('');
const error = ref('');
const failed = (refusal: Refusal): string =>
    sentence(refusal, say('list.failed'), say('list.signed_out'));

async function copyBoard(one: Card): Promise<void> {
    busy.value = one.id;
    error.value = '';
    const answer = await call<{ id: string }>('POST', `/reports/dashboards/${one.id}/copy`, {});
    busy.value = '';
    if (answer.ok) window.location.assign(`/reports/dashboards/${answer.data.id}?edit=1`);
    else error.value = failed(answer.refusal);
}

const deleting = ref<Card | null>(null);
const deleteError = ref('');
const deleteText = computed(() => {
    const people = deleting.value?.shareHealth?.people ?? 0;
    return people === 0
        ? say('ask.delete_plain')
        : say(people === 1 ? 'ask.delete_shared_one' : 'ask.delete_shared', { people });
});
async function remove(): Promise<void> {
    const one = deleting.value;
    if (!one) return;
    busy.value = one.id;
    deleteError.value = '';
    const answer = await call('DELETE', `/reports/dashboards/${one.id}`);
    busy.value = '';
    if (!answer.ok && answer.refusal.status !== 404) {
        deleteError.value = failed(answer.refusal);
        return;
    }
    deleting.value = null;
    boards.value = boards.value.filter((board) => board.id !== one.id);
    walls.value = walls.value.filter((wall) => wall.dashboard_id !== one.id);
}
// "TV mode" of the live floor leads here: to the walls, with the one for the floor begun
const floor = ref(false);
onMounted(() => {
    if (window.location.hash !== '#walls' || !may('reports.supervisor.live')) return;
    floor.value = true;
    void nextTick(() => document.getElementById('walls')?.scrollIntoView({ block: 'end' }));
});
</script>

<template>
    <ReportShell :copy="pages" active="dashboards" :title="say('list.title')">
        <template #sub>{{ say('list.sub') }}</template>
        <template v-if="may('reports.dashboards.create')" #actions>
            <a href="/reports/dashboards/new" class="rp-btn p" data-testid="board-new">{{
                say('list.new')
            }}</a>
        </template>

        <p v-if="error" class="rb-note is-bad" role="alert">{{ error }}</p>

        <section v-if="may('reports.dashboards.create') || mine.length" data-testid="boards-mine">
            <h2 class="rb-over">{{ say('list.mine') }}</h2>
            <div v-if="mine.length === 0" class="rb-empty">
                <h3>{{ say('list.none_mine') }}</h3>
                <p>{{ say('list.none_mine_text') }}</p>
            </div>
            <ul v-else class="rb-boards">
                <li v-for="one in mine" :key="one.id" class="rp-card rb-board" :data-board="one.id">
                    <a :href="`/reports/dashboards/${one.id}`" class="rb-board-n">{{ one.name }}</a>
                    <p class="rb-hint">
                        {{ count(one) }} · {{ say('list.changed', { when: day(one.updated_at) }) }}
                    </p>
                    <span class="rb-badge">{{ sharing(one) }}</span>
                    <p
                        v-for="line in warnings(one)"
                        :key="line"
                        class="rb-board-w"
                        data-testid="share-warning"
                    >
                        <span aria-hidden="true">▲</span> {{ line }}
                    </p>
                    <div v-if="may('reports.dashboards.create')" class="rb-row">
                        <a :href="`/reports/dashboards/${one.id}?edit=1`" class="rp-btn">{{
                            say('list.edit')
                        }}</a>
                        <button
                            type="button"
                            class="rp-btn"
                            :disabled="busy === one.id"
                            @click="copyBoard(one)"
                        >
                            {{ say('list.copy') }}
                        </button>
                        <button
                            type="button"
                            class="rp-btn is-quiet-bad"
                            data-testid="board-delete"
                            @click="deleting = one"
                        >
                            {{ say('list.delete') }}
                        </button>
                    </div>
                </li>
            </ul>
        </section>

        <section v-if="starters.length">
            <h2 class="rb-over">{{ say('list.start') }}</h2>
            <ul class="rb-boards">
                <li v-for="one in starters" :key="one.key" class="rp-card rb-board">
                    <strong class="rb-board-n">{{ one.name }}</strong>
                    <p class="rb-hint">{{ one.text }}</p>
                    <div class="rb-row">
                        <a
                            :href="`/reports/dashboards/new?from=${one.key}`"
                            class="rp-btn"
                            :data-testid="`starter-${one.key}`"
                            >{{ say('list.use') }}</a
                        >
                    </div>
                </li>
            </ul>
        </section>

        <section data-testid="boards-shared">
            <h2 class="rb-over">{{ say('list.shared') }}</h2>
            <p v-if="others.length === 0" class="rb-hint">{{ say('list.none_shared') }}</p>
            <ul v-else class="rb-boards">
                <li
                    v-for="one in others"
                    :key="one.id"
                    class="rp-card rb-board"
                    :data-board="one.id"
                >
                    <a :href="`/reports/dashboards/${one.id}`" class="rb-board-n">{{ one.name }}</a>
                    <p class="rb-hint">
                        {{ say('list.by', { name: one.owner }) }} · {{ count(one) }}
                    </p>
                    <span class="rb-badge">{{ sharing(one) }}</span>
                    <div v-if="may('reports.dashboards.create')" class="rb-row">
                        <button
                            type="button"
                            class="rp-btn"
                            :disabled="busy === one.id"
                            @click="copyBoard(one)"
                        >
                            {{ say('list.copy') }}
                        </button>
                    </div>
                </li>
            </ul>
        </section>

        <section v-if="may('reports.dashboards.create')" id="walls" data-testid="walls-section">
            <h2 class="rb-over">{{ say('walls.title') }}</h2>
            <div class="rp-card rb-wallbox">
                <p class="rb-hint">{{ say('walls.sub') }}</p>
                <WallList
                    :walls="walls"
                    :boards="names"
                    :timezone="timezone"
                    :say="say"
                    @ended="(gone: string) => (walls = walls.filter((wall) => wall.id !== gone))"
                />
                <template v-if="may('reports.supervisor.live')">
                    <button
                        v-if="!floor"
                        type="button"
                        class="rp-btn"
                        data-testid="wall-floor"
                        @click="floor = true"
                    >
                        {{ say('walls.floor_open') }}
                    </button>
                    <WallMaker
                        v-else
                        :dashboard-id="null"
                        :life="tvLife"
                        :say="say"
                        @opened="walls = $event"
                    />
                </template>
            </div>
        </section>

        <ConfirmBox
            v-if="deleting"
            :title="say('ask.delete_title', { name: deleting.name })"
            :text="deleteText"
            :badge="deleting.sharing === 'private' ? '' : say('ask.others')"
            :verb="say('ask.delete')"
            :cancel="say('ask.cancel')"
            :busy="busy === deleting.id"
            :error="deleteError"
            final
            @yes="remove"
            @no="deleting = null"
        />
    </ReportShell>
</template>
