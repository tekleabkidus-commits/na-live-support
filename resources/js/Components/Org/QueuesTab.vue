<script setup lang="ts">
// B5-J05, J06, J13, J20: the queues under their departments. The row says how a queue works and what is wrong with it;
// opening it shows what will happen next.
import { computed, inject, ref } from 'vue';
import CountdownChip from '../Rbac/CountdownChip.vue';
import OrderHandle from './OrderHandle.vue';
import QueueDetail from './QueueDetail.vue';
import { initials, ORG, strategyGlyph, type Dept, type Queue } from './types';
import { useOrder } from './useOrder';

const props = defineProps<{ brokenRules: { id: string; name: string }[] }>();
const open = defineModel<string | null>('open', { required: true });
const emit = defineEmits<{ department: [id: string] }>();
const org = inject(ORG)!;
const { t, tr } = org;
const FACES = 4;

const broken = computed(() => props.brokenRules.map((rule) => rule.name).join(', '));
const groups = computed(() =>
    org.departments.value.map((dept) => ({
        dept,
        queues: org.queues.value.filter((queue) => queue.department_id === dept.id),
    })),
);
const mayEdit = computed(() => org.can['org.queues.manage'] === true);

/** A row is dragged inside its department only: another department is a restructure, not an order. */
const home = ref<string | null>(null);
const order = useOrder({
    move: (from, to) => {
        const queue = groups.value.find((group) => group.dept.id === home.value)?.queues[from];
        if (queue) void org.moveQueue(queue, to);
    },
});

/** B5-J06: each warning names what is wrong. */
function warnings(queue: Queue, dept: Dept): string[] {
    const out = queue.members
        .filter((member) => member.config_error)
        .map((member) => tr(t.queues.warn_member, { name: member.name, department: dept.label }));
    if (!queue.is_active && queue.rules_targeting.length > 0)
        out.push(
            tr(t.queues.warn_rules, {
                rules: queue.rules_targeting.map((rule) => rule.name).join(', '),
            }),
        );
    for (const gap of queue.missing)
        out.push(tr(t.queues.warn_language, { language: gap.language }));
    return out;
}
function count(list: string[]): string {
    return list.length === 1 ? t.queues.warnings_one : tr(t.queues.warnings, { n: list.length });
}
</script>

<template>
    <section data-testid="org-queues" class="og-stack">
        <div v-if="brokenRules.length > 0" class="og-warnbox" data-testid="org-broken-rules">
            <p class="og-warn-t">{{ t.queues.broken_rules }}</p>
            <p>{{ broken }}</p>
            <a class="og-btn warn" href="/admin/workflow/rules">{{ t.queues.open_rules }}</a>
        </div>
        <p v-if="groups.length === 0" class="og-empty">{{ t.departments.empty }}</p>
        <div v-for="{ dept, queues } in groups" :key="dept.id">
            <div class="og-group">
                <h3>{{ dept.label }}</h3>
                <span>{{
                    queues.length === 0
                        ? t.queues.none
                        : queues.length === 1
                          ? t.departments.queue_count_one
                          : tr(t.departments.queue_count, { count: queues.length })
                }}</span>
            </div>
            <div v-if="queues.length === 0" class="og-warnbox" data-testid="queues-none">
                <p class="og-warn-t">
                    {{ tr(t.departments.no_queues_title, { name: dept.label }) }}
                </p>
                <p>{{ t.departments.no_queues_body }}</p>
                <button
                    v-if="mayEdit"
                    type="button"
                    class="og-btn p"
                    data-testid="create-queue-here"
                    @click="org.startNew('queue', dept.id)"
                >
                    {{ t.departments.create_queue }}
                </button>
            </div>
            <div v-else class="og-card">
                <div
                    v-if="!dept.default_queue_id"
                    class="og-warnbox flat"
                    data-testid="queues-no-default"
                >
                    <p>{{ tr(t.queues.no_default, { name: dept.label }) }}</p>
                    <button type="button" class="og-btn warn" @click="emit('department', dept.id)">
                        {{ t.departments.set_default }}
                    </button>
                </div>
                <div
                    v-for="(queue, index) in queues"
                    :key="queue.id"
                    class="og-queue"
                    :data-queue-card="queue.name"
                    :class="{ over: home === dept.id && order.over.value === index }"
                    v-bind="home === dept.id ? order.row(index) : {}"
                >
                    <div class="og-row q">
                        <span v-if="queue.is_rg" class="og-lock" aria-hidden="true">🔒</span>
                        <span
                            v-else-if="mayEdit"
                            class="og-grip"
                            aria-hidden="true"
                            v-bind="order.grip(index)"
                            @pointerdown="home = dept.id"
                            >⠿</span
                        >
                        <button
                            type="button"
                            class="og-name fill"
                            :aria-expanded="open === queue.id"
                            @click="open = open === queue.id ? null : queue.id"
                        >
                            <span>{{ queue.name }}</span>
                            <span v-if="queue.id === dept.default_queue_id" class="og-chip">{{
                                t.queues.default
                            }}</span>
                            <span v-if="queue.is_rg" class="og-chip info" data-testid="rg-final">{{
                                t.queues.rg_final
                            }}</span>
                            <span v-if="!queue.is_active" class="og-chip" data-testid="queue-off">{{
                                t.off
                            }}</span>
                            <span
                                v-if="warnings(queue, dept).length > 0"
                                class="og-chip warn"
                                :title="warnings(queue, dept).join('\n')"
                                data-testid="queue-config-warning"
                                >{{ count(warnings(queue, dept)) }}</span
                            >
                        </button>
                        <span class="og-chip strategy" :data-strategy-badge="queue.strategy"
                            ><span aria-hidden="true">{{ strategyGlyph(queue.strategy) }}</span>
                            {{ t.queues['strategy_' + queue.strategy] }}</span
                        >
                        <span class="og-people">
                            <span class="og-faces" aria-hidden="true">
                                <span
                                    v-for="member in queue.members.slice(0, FACES)"
                                    :key="member.user_id"
                                    class="og-face"
                                    :class="{ temp: member.via === 'temporary' }"
                                    >{{ initials(member.name) }}</span
                                >
                                <span v-if="queue.members.length > FACES" class="og-more"
                                    >+{{ queue.members.length - FACES }}</span
                                >
                            </span>
                            <span class="og-only-sr">{{
                                tr(t.queues.people, { count: queue.members.length })
                            }}</span>
                            <span
                                v-for="member in queue.members.filter(
                                    (m) => m.via === 'temporary' && m.expires_at,
                                )"
                                :key="'t-' + member.user_id"
                                class="og-chip dashed"
                                data-testid="temporary-chip"
                                ><CountdownChip
                                    :expires-at="member.expires_at!"
                                    :prefix="member.name + ' ·'"
                            /></span>
                        </span>
                        <span class="og-cap">{{
                            tr(t.queues.capacity, {
                                count: queue.capacity_per_agent ?? org.capacityDefault,
                            })
                        }}</span>
                        <OrderHandle
                            v-if="mayEdit"
                            :up="tr(t.departments.move_up, { name: queue.name })"
                            :down="tr(t.departments.move_down, { name: queue.name })"
                            :first="index === 0 || org.busy.value"
                            :last="index === queues.length - 1 || org.busy.value"
                            :name="queue.id"
                            @move="void org.moveQueue(queue, index + $event)"
                        />
                    </div>
                    <p v-if="queue.is_rg" class="og-rg" data-testid="rg-note">
                        {{ t.queues.rg_note }}
                    </p>
                    <QueueDetail
                        v-if="open === queue.id"
                        :queue="queue"
                        :dept="dept"
                        :warnings="warnings(queue, dept)"
                    />
                </div>
            </div>
        </div>
        <p v-if="org.failed.value?.at === 'order'" role="alert" class="og-error">
            {{ org.failed.value.text }}
        </p>
    </section>
</template>
