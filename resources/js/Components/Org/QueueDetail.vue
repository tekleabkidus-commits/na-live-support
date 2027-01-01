<script setup lang="ts">
// One open queue (Doc 11 §8, B5-J07 … J15, J17): what will happen with its next tickets, who is in it, what a customer is
// told, and the two ways to stop it — the one that can be undone first.
import { computed, inject, ref, watch } from 'vue';
import CountdownChip from '../Rbac/CountdownChip.vue';
import AddPerson from './AddPerson.vue';
import BoostList from './BoostList.vue';
import PullInBox from './PullInBox.vue';
import StrategyPanel from './StrategyPanel.vue';
import { initials, ORG, type Dept, type Queue, type QueueMember } from './types';

const props = defineProps<{ queue: Queue; dept: Dept; warnings: string[] }>();
const org = inject(ORG)!;
const { t, tr } = org;
const mayEdit = computed(() => org.can['org.queues.manage'] === true);
const at = (what: string): string => what + ':' + props.queue.id;
const refused = (what: string): string | null =>
    org.failed.value?.at === at(what) ? org.failed.value.text : null;

const fresh = () => ({
    name: props.queue.name,
    strategy: props.queue.strategy,
    capacity: props.queue.capacity_per_agent === null ? '' : String(props.queue.capacity_per_agent),
});
const form = ref(fresh());
watch(
    () => props.queue.updated_at,
    () => (form.value = fresh()),
);
const changes = computed(() => {
    const was = fresh();
    const out: Record<string, unknown> = {};
    if (form.value.name !== was.name) out.name = form.value.name;
    if (form.value.strategy !== was.strategy) out.assignment_strategy = form.value.strategy;
    const capacity = String(form.value.capacity).trim();
    if (capacity !== was.capacity)
        out.capacity_per_agent = capacity === '' ? null : Number(capacity);
    return out;
});

const tag = ref('');
async function addTag(): Promise<void> {
    const wanted = tag.value.trim();
    if (wanted === '') return;
    if (props.queue.routing_tags.includes(wanted)) {
        tag.value = '';
        return;
    }
    if (
        await org.saveQueue(
            props.queue,
            { routing_tags: [...props.queue.routing_tags, wanted] },
            at('tags'),
        )
    )
        tag.value = '';
}
const dropTag = (gone: string): void =>
    void org.saveQueue(
        props.queue,
        { routing_tags: props.queue.routing_tags.filter((one) => one !== gone) },
        at('tags'),
    );

const teamsHere = computed(() =>
    org.teams.value.filter((team) => props.queue.team_ids.includes(team.id)),
);
const teamsOut = computed(() =>
    org.teams.value.filter((team) => !props.queue.team_ids.includes(team.id)),
);
const team = ref('');
async function linkTeam(): Promise<void> {
    if (team.value !== '' && (await org.linkTeam(props.queue, team.value, true))) team.value = '';
}
function from(member: QueueMember): string {
    if (member.via === 'direct') return t.queues.direct;
    if (member.via === 'team') return tr(t.queues.via_team, { team: member.team_name ?? '' });
    return t.queues.temporary;
}

const pulling = ref(false);
const strategy = ref<InstanceType<typeof StrategyPanel> | null>(null);
const nobody = computed(() => {
    const b = props.queue.breakdown;
    const parts = [
        tr(b.members === 1 ? t.queues.nobody_members_one : t.queues.nobody_members, {
            n: b.members,
        }),
        tr(t.queues.nobody_online, { n: b.online }),
        tr(t.queues.nobody_full, { n: b.at_capacity }),
        ...props.queue.missing.map((gap) => tr(t.queues.nobody_skill, { language: gap.language })),
    ];
    const waiting = tr(b.waiting === 1 ? t.queues.nobody_waiting_one : t.queues.nobody_waiting, {
        n: b.waiting,
    });
    return `${parts.join(' · ')}. ${b.waiting > 0 ? waiting : ''}`;
});
const bands = computed(() => [
    [t.queues.estimate_under, t.queues.estimate_quote_short],
    [t.queues.estimate_mid, t.queues.estimate_quote_medium],
    [t.queues.estimate_over, t.queues.estimate_quote_long],
    [
        t.queues.estimate_closed,
        props.queue.opens_at === null
            ? t.queues.estimate_never
            : tr(t.queues.estimate_quote_closed, { time: props.queue.opens_at }),
    ],
]);
const falls = computed(() => props.dept.default_queue_name);
const isDefault = computed(() => props.dept.default_queue_id === props.queue.id);
</script>

<template>
    <div class="og-detail">
        <ul v-if="warnings.length > 0" class="og-warnbox og-list" data-testid="queue-warnings">
            <li v-for="warning in warnings" :key="warning">
                <span aria-hidden="true">▲ </span>{{ warning }}
            </li>
        </ul>

        <!-- J14: the numbers behind "nobody", and what can be done about it -->
        <div
            v-if="queue.breakdown.free === 0 && queue.is_active"
            class="og-warnbox"
            data-testid="no-eligible-banner"
        >
            <p class="og-warn-t">{{ t.queues.no_eligible_title }}</p>
            <p>{{ nobody }}</p>
            <div class="og-acts">
                <button
                    v-if="org.can['org.queues.pull_in']"
                    type="button"
                    class="og-btn p"
                    data-testid="pull-in-button"
                    @click="pulling = true"
                >
                    {{ t.queues.pull_in }}
                </button>
                <button
                    v-if="queue.strategy === 'skill_based' && mayEdit"
                    type="button"
                    class="og-btn warn"
                    data-testid="change-fallback"
                    @click="strategy?.toFallback()"
                >
                    {{ t.queues.change_fallback }}
                </button>
            </div>
        </div>

        <form
            v-if="mayEdit"
            class="og-form three"
            @submit.prevent="void org.saveQueue(queue, changes, at('queue'))"
        >
            <label class="og-field">
                <span>{{ t.queues.name }}</span>
                <input
                    v-model="form.name"
                    class="og-in"
                    required
                    maxlength="120"
                    data-testid="queue-name"
                />
            </label>
            <label class="og-field">
                <span>{{ t.queues.strategy }}</span>
                <select v-model="form.strategy" class="og-in" data-testid="queue-strategy">
                    <option
                        v-for="one in ['round_robin', 'load_based', 'skill_based']"
                        :key="one"
                        :value="one"
                    >
                        {{ t.queues['strategy_' + one] }}
                    </option>
                </select>
            </label>
            <label class="og-field">
                <span>{{ t.queues.capacity_label }}</span>
                <input
                    v-model="form.capacity"
                    class="og-in"
                    type="number"
                    min="1"
                    max="200"
                    :placeholder="tr(t.queues.capacity_default, { count: org.capacityDefault })"
                    data-testid="queue-capacity"
                />
            </label>
            <div class="og-acts wide">
                <button
                    type="submit"
                    class="og-btn p"
                    :disabled="Object.keys(changes).length === 0 || org.busy.value"
                    data-testid="queue-save"
                >
                    {{ t.save }}
                </button>
                <p v-if="refused('queue')" role="alert" class="og-error">{{ refused('queue') }}</p>
            </div>
        </form>

        <StrategyPanel ref="strategy" :queue="queue" />
        <BoostList :queue="queue" />

        <!-- J12: who is in the queue and by which way, and the tags that lead here -->
        <div class="og-part">
            <h4 class="og-h">{{ tr(t.queues.members_title, { queue: queue.name }) }}</h4>
            <p v-if="queue.members.length === 0" class="soft">{{ t.queues.no_members }}</p>
            <div v-for="member in queue.members" :key="member.user_id" class="og-line">
                <span aria-hidden="true" class="og-face">{{ initials(member.name) }}</span>
                <span class="og-line-n">{{ member.name }}</span>
                <span v-if="member.config_error" class="og-chip warn">{{
                    tr(t.queues.config_error, { department: dept.label })
                }}</span>
                <span class="og-count end" :data-provenance="member.via">
                    {{ from(member) }}
                    <CountdownChip
                        v-if="member.via === 'temporary' && member.expires_at"
                        :expires-at="member.expires_at"
                        :prefix="t.queues.temporary_prefix"
                    />
                </span>
                <button
                    v-if="
                        (member.via === 'direct' && mayEdit) ||
                        (member.via === 'temporary' && org.can['org.queues.pull_in'])
                    "
                    type="button"
                    class="og-btn sm"
                    :disabled="org.busy.value"
                    :aria-label="
                        tr(t.queues.remove_member, { name: member.name, queue: queue.name })
                    "
                    data-testid="queue-member-remove"
                    @click="void org.removeQueueMember(queue, member)"
                >
                    {{ t.remove }}
                </button>
            </div>
            <p v-if="refused('out')" role="alert" class="og-error">{{ refused('out') }}</p>
            <AddPerson
                v-if="mayEdit"
                :label="tr(t.add.to_queue, { name: queue.name })"
                :placeholder="t.add.choose"
                :button="t.add.button"
                :everyone="t.add.everyone"
                :staff="org.staff.value"
                :taken="queue.members.map((m) => m.user_id)"
                :busy="org.busy.value"
                testid="queue-add-person"
                @add="void org.addPerson('queue', queue.id, $event)"
            />
            <p v-if="org.failed.value?.at === 'add:' + queue.id" role="alert" class="og-error">
                {{ t.add.failed }}
            </p>
            <h4 class="og-h">{{ t.queues.teams_title }}</h4>
            <ul class="og-tags">
                <li v-if="teamsHere.length === 0" class="soft">{{ t.queues.no_teams }}</li>
                <li v-for="one in teamsHere" :key="one.id" class="og-tag">
                    {{ one.name }}
                    <button
                        v-if="mayEdit"
                        type="button"
                        :disabled="org.busy.value"
                        :aria-label="tr(t.queues.team_out, { team: one.name, queue: queue.name })"
                        data-testid="queue-team-out"
                        @click="void org.linkTeam(queue, one.id, false)"
                    >
                        ✕
                    </button>
                </li>
            </ul>
            <form
                v-if="mayEdit && teamsOut.length > 0"
                class="og-inline bare"
                @submit.prevent="void linkTeam()"
            >
                <label class="og-field">
                    <span>{{ tr(t.queues.team_in, { queue: queue.name }) }}</span>
                    <select v-model="team" class="og-in" data-testid="queue-team-select">
                        <option value="" disabled>{{ t.queues.choose_team }}</option>
                        <option v-for="one in teamsOut" :key="one.id" :value="one.id">
                            {{ one.name }}
                        </option>
                    </select>
                </label>
                <button type="submit" class="og-btn" :disabled="team === '' || org.busy.value">
                    {{ t.add.button }}
                </button>
            </form>
            <p v-if="refused('teams')" role="alert" class="og-error">{{ refused('teams') }}</p>

            <h4 class="og-h">{{ t.queues.tags_title }}</h4>
            <p class="soft">{{ t.queues.tags_hint }}</p>
            <ul class="og-tags">
                <li v-for="one in queue.routing_tags" :key="one" class="og-tag" :data-tag="one">
                    {{ one }}
                    <button
                        v-if="mayEdit"
                        type="button"
                        :disabled="org.busy.value"
                        :aria-label="tr(t.queues.tag_remove, { tag: one })"
                        :data-tag-remove="one"
                        @click="dropTag(one)"
                    >
                        ✕
                    </button>
                </li>
            </ul>
            <form v-if="mayEdit" class="og-inline bare" @submit.prevent="void addTag()">
                <label class="og-field">
                    <span>{{ t.queues.tag_add }}</span>
                    <input v-model="tag" class="og-in" maxlength="60" data-testid="tag-input" />
                </label>
                <button
                    type="submit"
                    class="og-btn"
                    :disabled="tag.trim() === '' || org.busy.value"
                    data-testid="tag-add"
                >
                    {{ t.add.button }}
                </button>
            </form>
            <p v-if="refused('tags')" role="alert" class="og-error">{{ refused('tags') }}</p>
        </div>

        <!-- J15: the bands as a customer reads them; SEC-05 keeps every number of the queue inside -->
        <div class="og-part">
            <h4 class="og-h">{{ t.queues.estimate_title }}</h4>
            <dl class="og-bands" data-testid="estimate-panel">
                <div v-for="[when, words] in bands" :key="when">
                    <dt>{{ when }}</dt>
                    <dd>{{ words }}</dd>
                </div>
            </dl>
            <p class="og-aside">{{ t.queues.estimate_note }}</p>
        </div>

        <!-- J17: what can be undone comes first -->
        <template v-if="mayEdit">
            <div v-if="queue.is_active" class="og-stop" data-testid="queue-deactivate-card">
                <b>{{ tr(t.queues.deactivate_title, { name: queue.name }) }}</b>
                <p>{{ tr(t.queues.deactivate_body, { count: queue.open_tickets }) }}</p>
                <div v-if="queue.rules_targeting.length > 0" data-testid="rules-fall">
                    <p>{{ t.queues.deactivate_rules_note }}</p>
                    <ul>
                        <li v-for="rule in queue.rules_targeting" :key="rule.id">
                            {{ rule.name }} → {{ falls }}
                        </li>
                    </ul>
                </div>
                <p v-if="isDefault" class="og-warn-t">
                    {{ t.refused.queue_is_department_default }}
                </p>
                <button
                    type="button"
                    class="og-btn p"
                    :disabled="isDefault || org.busy.value"
                    data-testid="queue-deactivate-button"
                    @click="void org.deactivateQueue(queue)"
                >
                    {{ t.queues.deactivate_button }}
                </button>
                <p v-if="refused('stop')" role="alert" class="og-error">{{ refused('stop') }}</p>
            </div>
            <div v-else class="og-stop" data-testid="queue-activate-card">
                <b>{{ tr(t.queues.activate_title, { name: queue.name }) }}</b>
                <p>{{ t.queues.activate_body }}</p>
                <button
                    type="button"
                    class="og-btn p"
                    :disabled="org.busy.value"
                    data-testid="queue-activate-button"
                    @click="void org.saveQueue(queue, { is_active: true }, at('stop'))"
                >
                    {{ t.departments.activate }}
                </button>
                <p v-if="refused('stop')" role="alert" class="og-error">{{ refused('stop') }}</p>
            </div>
            <div class="og-stop red" data-testid="queue-danger-delete">
                <b>{{ tr(t.queues.qdelete_title, { name: queue.name }) }}</b>
                <p>{{ t.queues.qdelete_body }}</p>
                <a
                    :href="'/admin/organization/queues/' + queue.id + '/delete-wizard'"
                    class="og-btn danger"
                    data-testid="queue-delete-wizard-link"
                    >{{ t.queues.qdelete_button }}</a
                >
            </div>
        </template>
        <PullInBox v-if="pulling" :queue="queue" @close="pulling = false" />
    </div>
</template>
