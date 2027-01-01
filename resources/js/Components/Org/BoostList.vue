<script setup lang="ts">
// Doc 11 FR-12, BR-01, EC-05 (B5-J10, J11): the boosts in the order that counts, and under them the one rule that stands
// above them all. That row has no buttons at all: nobody can move it or switch it off (N-12).
import { computed, inject } from 'vue';
import OrderHandle from './OrderHandle.vue';
import { BOOSTS, ORG, type Queue } from './types';
import { followFocus, useOrder } from './useOrder';

const props = defineProps<{ queue: Queue }>();
const org = inject(ORG)!;
const { t, tr } = org;
const at = computed(() => 'boosts:' + props.queue.id);
const mayEdit = computed(() => org.can['org.queues.manage'] === true);
const left = computed(() => BOOSTS.filter((boost) => !props.queue.boosts.includes(boost)));
const name = (boost: string): string => t.queues.boost[boost] ?? boost;

const save = (boosts: string[], said?: string): Promise<boolean> =>
    org.saveQueue(props.queue, { priority_rules: boosts }, at.value, said);
async function move(from: number, to: number): Promise<void> {
    const boosts = [...props.queue.boosts];
    const [one] = boosts.splice(from, 1);
    if (one === undefined || to < 0 || to > boosts.length) return;
    boosts.splice(to, 0, one);
    if (await save(boosts, tr(t.moved, { name: name(one), n: to + 1, of: boosts.length })))
        await followFocus(one, to - from);
}
const order = useOrder({ move: (from, to) => void move(from, to) });
</script>

<template>
    <div class="og-part">
        <h4 :id="'boosts-' + queue.id" class="og-h">{{ t.queues.boosts_title }}</h4>
        <p v-if="queue.boosts.length === 0" class="soft">{{ t.queues.no_boosts }}</p>
        <div
            class="og-boosts"
            role="list"
            :aria-labelledby="'boosts-' + queue.id"
            data-testid="boost-list"
        >
            <div
                v-for="(boost, index) in queue.boosts"
                :key="boost"
                role="listitem"
                class="og-line soft-bg"
                :class="{ over: order.over.value === index }"
                :data-boost-row="boost"
                v-bind="order.row(index)"
            >
                <span v-if="mayEdit" class="og-grip" aria-hidden="true" v-bind="order.grip(index)"
                    >⠿</span
                >
                <span class="og-turn">{{ index + 1 }}</span>
                <span class="og-line-n">{{ name(boost) }}</span>
                <span
                    v-if="boost === 'vip'"
                    class="og-chip warn"
                    data-testid="vip-source-warning"
                    >{{ t.queues.vip_warning }}</span
                >
                <span v-if="mayEdit" class="og-end">
                    <OrderHandle
                        :up="tr(t.departments.move_up, { name: name(boost) })"
                        :down="tr(t.departments.move_down, { name: name(boost) })"
                        :first="index === 0 || org.busy.value"
                        :last="index === queue.boosts.length - 1 || org.busy.value"
                        :name="boost"
                        @move="void move(index, index + $event)"
                    />
                    <button
                        type="button"
                        class="og-arrow"
                        :disabled="org.busy.value"
                        :aria-label="tr(t.queues.boost_off, { name: name(boost) })"
                        :data-boost-off="boost"
                        @click="void save(queue.boosts.filter((one) => one !== boost))"
                    >
                        ✕
                    </button>
                </span>
            </div>
            <div
                role="listitem"
                class="og-line locked"
                data-testid="starvation-row"
                aria-describedby="starvation-caption"
            >
                <span aria-hidden="true">🔒</span>
                <span class="og-line-n">{{
                    tr(t.queues.starvation_label, { minutes: org.starvationMinutes })
                }}</span>
            </div>
        </div>
        <p id="starvation-caption" class="soft">{{ t.queues.starvation_caption }}</p>
        <div v-if="mayEdit && left.length > 0" class="og-acts">
            <button
                v-for="boost in left"
                :key="boost"
                type="button"
                class="og-btn dashed"
                :disabled="org.busy.value"
                :data-boost-add="boost"
                @click="void save([...queue.boosts, boost])"
            >
                + {{ name(boost) }}
            </button>
        </div>
        <p v-if="org.failed.value?.at === at" role="alert" class="og-error">
            {{ org.failed.value.text }}
        </p>
        <!-- EC-05: the boost reads a tag that agents may write -->
        <p v-if="queue.boosts.includes('vip')" class="og-warnbox" data-testid="vip-source-note">
            {{ t.queues.vip_note }}
        </p>
    </div>
</template>
