<script setup lang="ts">
// B5-J02, J20: the departments in the order everybody sees elsewhere. The open one shows its fields (J03).
import { computed, inject } from 'vue';
import DepartmentDetail from './DepartmentDetail.vue';
import OrderHandle from './OrderHandle.vue';
import { ORG } from './types';
import { useOrder } from './useOrder';

const open = defineModel<string | null>('open', { required: true });
const org = inject(ORG)!;
const { t, tr } = org;
const list = org.departments;
const mayEdit = computed(() => org.can['org.departments.manage'] === true);
const order = useOrder({ move: (from, to) => void org.moveDepartment(list.value[from]!, to) });
</script>

<template>
    <section data-testid="org-departments" class="og-stack">
        <p v-if="list.length === 0" class="og-empty" data-testid="org-no-departments">
            {{ t.departments.empty }}
        </p>
        <ul v-else class="og-card og-list">
            <li
                v-for="(dept, index) in list"
                :key="dept.id"
                class="og-row"
                :class="{ over: order.over.value === index }"
                :data-department-row="dept.slug"
                v-bind="order.row(index)"
            >
                <span v-if="mayEdit" class="og-grip" aria-hidden="true" v-bind="order.grip(index)"
                    >⠿</span
                >
                <button
                    type="button"
                    class="og-name"
                    :aria-expanded="open === dept.id"
                    @click="open = open === dept.id ? null : dept.id"
                >
                    {{ dept.label }}
                </button>
                <span class="og-badges">
                    <span v-if="dept.default_queue_name" class="og-chip">{{
                        tr(t.departments.default_badge, { queue: dept.default_queue_name })
                    }}</span>
                    <span v-else class="og-chip warn" data-testid="dept-no-default">{{
                        t.departments.no_default
                    }}</span>
                    <span v-if="!dept.is_active" class="og-chip" data-testid="dept-off">{{
                        t.off
                    }}</span>
                </span>
                <span class="og-count">{{
                    dept.queue_count === 1
                        ? t.departments.queue_count_one
                        : tr(t.departments.queue_count, { count: dept.queue_count })
                }}</span>
                <OrderHandle
                    v-if="mayEdit"
                    :up="tr(t.departments.move_up, { name: dept.label })"
                    :down="tr(t.departments.move_down, { name: dept.label })"
                    :first="index === 0 || org.busy.value"
                    :last="index === list.length - 1 || org.busy.value"
                    :name="dept.slug"
                    @move="void org.moveDepartment(dept, index + $event)"
                />
            </li>
        </ul>
        <p v-if="org.failed.value?.at === 'order'" role="alert" class="og-error">
            {{ org.failed.value.text }}
        </p>
        <template v-for="(dept, index) in list" :key="'d-' + dept.id">
            <DepartmentDetail v-if="open === dept.id" :dept="dept" :place="index + 1" />
        </template>
        <!-- Doc 11 §8: a department without a queue is said out loud. Its default can only be a queue of its own (EC-10). -->
        <div
            v-for="dept in list.filter((d) => d.queue_count === 0)"
            :key="'w-' + dept.id"
            class="og-warnbox"
            data-testid="dept-no-queues"
        >
            <p class="og-warn-t">{{ tr(t.departments.no_queues_title, { name: dept.label }) }}</p>
            <p>{{ t.departments.no_queues_body }}</p>
            <button
                v-if="org.can['org.queues.manage']"
                type="button"
                class="og-btn p"
                @click="org.startNew('queue', dept.id)"
            >
                {{ t.departments.create_queue }}
            </button>
        </div>
    </section>
</template>
