<script setup lang="ts">
// Doc 11 FR-01, FR-02, FR-03, BR-04: a department, a team or a queue is made here. As many as the company wants.
import { computed, inject, ref } from 'vue';
import DialogBox from './DialogBox.vue';
import { ORG, type Kind } from './types';

const props = defineProps<{ kind: Kind; departmentId?: string }>();
const emit = defineEmits<{ close: [] }>();
const org = inject(ORG)!;
const { t } = org;
const name = ref('');
const nameAm = ref('');
const department = ref(props.departmentId ?? org.departments.value[0]?.id ?? '');
const strategy = ref('round_robin');

const ready = computed(
    () => name.value.trim() !== '' && (props.kind !== 'queue' || department.value !== ''),
);
async function run(): Promise<void> {
    const text = name.value.trim();
    const body =
        props.kind === 'department'
            ? { name: { en: text, am: nameAm.value.trim() || null } }
            : props.kind === 'team'
              ? { name: text }
              : {
                    name: text,
                    department_id: department.value,
                    assignment_strategy: strategy.value,
                };
    if (await org.make(props.kind, body)) emit('close');
}
</script>

<template>
    <DialogBox
        :title="t.create[kind]"
        :close="t.wizard.close"
        testid="org-new-dialog"
        @close="emit('close')"
    >
        <form class="og-dialog-b" @submit.prevent="void run()">
            <label class="og-field">
                <span>{{ kind === 'department' ? t.departments.name_en : t.create.name }}</span>
                <input
                    v-model="name"
                    class="og-in"
                    required
                    maxlength="120"
                    data-autofocus
                    data-testid="new-name"
                />
            </label>
            <label v-if="kind === 'department'" class="og-field">
                <span>{{ t.departments.name_am }}</span>
                <input v-model="nameAm" class="og-in" maxlength="120" />
            </label>
            <p v-if="kind === 'department'" class="soft">{{ t.create.department_hint }}</p>
            <template v-if="kind === 'queue'">
                <label class="og-field">
                    <span>{{ t.create.in_department }}</span>
                    <select v-model="department" class="og-in" data-testid="new-department">
                        <option
                            v-for="dept in org.departments.value"
                            :key="dept.id"
                            :value="dept.id"
                        >
                            {{ dept.label }}
                        </option>
                    </select>
                </label>
                <label class="og-field">
                    <span>{{ t.queues.strategy }}</span>
                    <select v-model="strategy" class="og-in">
                        <option
                            v-for="one in ['round_robin', 'load_based', 'skill_based']"
                            :key="one"
                            :value="one"
                        >
                            {{ t.queues['strategy_' + one] }}
                        </option>
                    </select>
                </label>
            </template>
            <p v-if="org.failed.value?.at === 'new'" role="alert" class="og-error">
                {{ org.failed.value.text }}
            </p>
            <div class="og-acts right">
                <button type="button" class="og-btn" @click="emit('close')">
                    {{ t.wizard.cancel }}
                </button>
                <button
                    type="submit"
                    class="og-btn p"
                    :disabled="!ready || org.busy.value"
                    data-testid="new-create"
                >
                    {{ t.create.button }}
                </button>
            </div>
        </form>
    </DialogBox>
</template>
