<script setup lang="ts">
// Doc 11 FR-09, FR-10, FR-11 (B5-J07, J08, J09): what the strategy will do now, from the strategy's own order.
import { computed, inject, ref } from 'vue';
import { initials, ORG, type Line, type Matcher, type Queue } from './types';

const props = defineProps<{ queue: Queue }>();
const org = inject(ORG)!;
const { t, tr } = org;
const at = computed(() => 'skill:' + props.queue.id);
const mayEdit = computed(() => org.can['org.queues.manage'] === true);
const temporary = computed(
    () => new Set(props.queue.members.filter((m) => m.via === 'temporary').map((m) => m.user_id)),
);
const first = computed(() => props.queue.lines.findIndex((line) => line.state === 'next'));

function place(line: Line, index: number): string {
    if (line.state !== 'next') return t.queues.rotation_skip;
    return index === first.value ? t.queues.rotation_next : t.queues.rotation_then;
}
function why(line: Line): string {
    return line.state === 'full'
        ? t.queues.at_capacity
        : line.state === 'away'
          ? t.queues.away
          : '';
}
const tie = computed(() => {
    const now = props.queue.tie;
    if (now === null) return t.queues.tiebreak;
    const name = props.queue.lines[0]?.name ?? '';
    return `${tr(now.by === 'idle' ? t.queues.tied_idle : t.queues.tied_id, { count: now.count, load: now.load, name })} ${t.queues.tiebreak}`;
});

/** FR-11 v1 has two rules, and a queue holds each at most once. */
const RULES: (Matcher & { key: string })[] = [
    { key: 'language', attribute: 'language', requirement: 'match' },
    { key: 'department', attribute: 'department', requirement: 'proficient' },
];
const rules = computed(() =>
    RULES.filter((rule) =>
        props.queue.skill_matchers.some((one) => one.attribute === rule.attribute),
    ),
);
const left = computed(() => RULES.filter((rule) => !rules.value.includes(rule)));
function save(next: (Matcher & { key: string })[]): void {
    const skill_matchers = next.map(({ attribute, requirement }) => ({ attribute, requirement }));
    void org.saveQueue(props.queue, { skill_matchers }, at.value);
}
const fallback = ref<HTMLElement | null>(null);
defineExpose({
    toFallback: () => {
        fallback.value?.scrollIntoView({ block: 'center' });
        fallback.value?.querySelector<HTMLInputElement>('input:checked, input')?.focus();
    },
});
</script>

<template>
    <div class="og-part">
        <div v-if="queue.strategy === 'round_robin'" data-testid="rotation-preview">
            <h4 class="og-h">{{ t.queues.rotation_title }}</h4>
            <p v-if="queue.lines.length === 0" class="soft">{{ t.queues.no_members }}</p>
            <ol class="og-list og-turns">
                <li
                    v-for="(line, index) in queue.lines"
                    :key="line.user_id"
                    class="og-line"
                    :class="{
                        next: index === first,
                        skip: line.state !== 'next',
                        temp: temporary.has(line.user_id),
                    }"
                    :data-turn="line.state"
                >
                    <span class="og-turn">{{ place(line, index) }}</span>
                    <span aria-hidden="true" class="og-face">{{ initials(line.name) }}</span>
                    <span class="og-line-n">{{ line.name }}</span>
                    <span v-if="temporary.has(line.user_id)" class="og-chip dashed">{{
                        t.queues.temporary
                    }}</span>
                    <span v-if="why(line)" class="soft">{{ why(line) }}</span>
                    <span class="og-cap end">{{ line.load }}/{{ line.capacity }}</span>
                </li>
            </ol>
            <p v-if="queue.lines.length > 0" class="soft">{{ t.queues.rotation_note }}</p>
        </div>

        <div v-if="queue.strategy === 'load_based'" data-testid="load-panel">
            <h4 class="og-h">{{ t.queues.load_title }}</h4>
            <p v-if="queue.lines.length === 0" class="soft">{{ t.queues.no_members }}</p>
            <ol class="og-list">
                <li
                    v-for="(line, index) in queue.lines"
                    :key="line.user_id"
                    class="og-load"
                    :data-turn="line.state"
                >
                    <span class="og-load-n">{{ line.name }}</span>
                    <span class="og-bar" aria-hidden="true"
                        ><span
                            :class="line.state"
                            :style="{
                                width:
                                    Math.min(
                                        100,
                                        Math.round((line.load / Math.max(1, line.capacity)) * 100),
                                    ) + '%',
                            }"
                        ></span
                    ></span>
                    <span class="og-cap"
                        >{{ line.load }}/{{ line.capacity
                        }}<template v-if="index === first"> · {{ t.queues.rotation_next }}</template
                        ><template v-else-if="line.state !== 'next'">
                            · {{ why(line) }}</template
                        ></span
                    >
                </li>
            </ol>
            <p class="og-aside" data-testid="tiebreak-note">{{ tie }}</p>
        </div>

        <div v-if="queue.strategy === 'skill_based'" data-testid="skill-panel">
            <h4 class="og-h">{{ t.queues.matcher_title }}</h4>
            <p v-if="rules.length === 0" class="soft">{{ t.queues.matcher_none }}</p>
            <div v-for="rule in rules" :key="rule.key" class="og-rule" :data-matcher="rule.key">
                <span class="og-box">{{ t.queues['matcher_' + rule.key + '_ticket'] }}</span>
                <span class="soft">{{ t.queues.matcher_must }}</span>
                <span class="og-box">{{ t.queues['matcher_' + rule.key + '_agent'] }}</span>
                <button
                    v-if="mayEdit"
                    type="button"
                    class="og-btn sm"
                    :disabled="org.busy.value"
                    :aria-label="
                        tr(t.queues.matcher_remove, {
                            rule: t.queues['matcher_' + rule.key + '_ticket'],
                        })
                    "
                    @click="save(rules.filter((one) => one !== rule))"
                >
                    {{ t.remove }}
                </button>
            </div>
            <div v-if="mayEdit && left.length > 0" class="og-acts">
                <button
                    v-for="rule in left"
                    :key="rule.key"
                    type="button"
                    class="og-btn dashed"
                    :disabled="org.busy.value"
                    :data-matcher-add="rule.key"
                    @click="save([...rules, rule])"
                >
                    + {{ t.queues['matcher_' + rule.key + '_ticket'] }}
                </button>
            </div>
            <fieldset ref="fallback" class="og-choices" :disabled="!mayEdit || org.busy.value">
                <legend class="og-h">{{ t.queues.fallback_title }}</legend>
                <label
                    v-for="one in ['wait', 'nearest_skill']"
                    :key="one"
                    class="og-choice"
                    :class="{ on: queue.skill_fallback === one }"
                    :data-fallback="one"
                >
                    <input
                        type="radio"
                        :name="'fallback-' + queue.id"
                        :value="one"
                        :checked="queue.skill_fallback === one"
                        @change="void org.saveQueue(queue, { skill_fallback: one }, at)"
                    />
                    <span
                        ><b>{{
                            one === 'wait' ? t.queues.fallback_wait : t.queues.fallback_nearest
                        }}</b
                        ><span>{{
                            one === 'wait'
                                ? t.queues.fallback_wait_body
                                : t.queues.fallback_nearest_body
                        }}</span></span
                    >
                </label>
            </fieldset>
            <p
                v-for="gap in queue.missing"
                :key="gap.language"
                class="og-warn-t"
                data-testid="hold-state"
            >
                {{
                    tr(
                        queue.skill_fallback === 'wait'
                            ? t.queues.holding_now
                            : t.queues.dropping_now,
                        { count: gap.waiting, language: gap.language },
                    )
                }}
            </p>
        </div>
        <p v-if="org.failed.value?.at === at" role="alert" class="og-error">
            {{ org.failed.value.text }}
        </p>
    </div>
</template>
