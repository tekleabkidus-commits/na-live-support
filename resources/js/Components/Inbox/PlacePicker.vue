<script setup lang="ts">
// Doc 06 §8's department / queue cascade, for the dialogs that name a place: the queues follow the
// department, and "routing decides" is an answer of its own.
import { computed } from 'vue';

export type Place = {
    id: string;
    name: string;
    queues: { id: string; name: string }[];
    keeps_assignee?: boolean;
};

const props = defineProps<{
    departments: Place[];
    department: string;
    queue: string;
    noDepartment?: string; // the words for "none", when none is allowed
    t: Record<string, string>;
}>();
const emit = defineEmits<{
    (e: 'update:department', id: string): void;
    (e: 'update:queue', id: string): void;
}>();

const queues = computed(
    () => props.departments.find((one) => one.id === props.department)?.queues ?? [],
);
const field = {
    borderColor: 'var(--ds-border-strong)',
    background: 'var(--ds-panel-bg)',
    color: 'var(--ds-text-primary)',
};
const value = (event: Event): string => (event.target as HTMLSelectElement).value;
</script>

<template>
    <div class="grid gap-2.5 sm:grid-cols-2">
        <label class="block text-[11px] font-semibold">
            {{ t.place_department }}
            <select
                data-testid="place-department"
                class="mt-1 block min-h-11 w-full rounded-md border px-2 text-xs font-normal sm:min-h-9"
                :style="field"
                :value="department"
                @change="
                    emit('update:department', value($event));
                    emit('update:queue', '');
                "
            >
                <option value="" :disabled="noDepartment === undefined">
                    {{ noDepartment ?? t.place_pick }}
                </option>
                <option v-for="one in departments" :key="one.id" :value="one.id">
                    {{ one.name }}
                </option>
            </select>
        </label>
        <label class="block text-[11px] font-semibold">
            {{ t.place_queue }}
            <select
                data-testid="place-queue"
                class="mt-1 block min-h-11 w-full rounded-md border px-2 text-xs font-normal disabled:opacity-60 sm:min-h-9"
                :style="field"
                :disabled="department === ''"
                :value="queue"
                @change="emit('update:queue', value($event))"
            >
                <option value="">{{ t.place_routing }}</option>
                <option v-for="one in queues" :key="one.id" :value="one.id">{{ one.name }}</option>
            </select>
        </label>
    </div>
</template>
