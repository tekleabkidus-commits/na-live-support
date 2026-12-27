<script setup lang="ts">
// ADR 0022: the one "add a person" control the Organization screen uses for a department
// and for a queue. It only picks a person; the page calls the existing doors.
import { computed, ref, useId } from 'vue';

const props = defineProps<{
    label: string;
    placeholder: string;
    button: string;
    everyone: string;
    staff: { id: string; name: string; email: string }[];
    taken: string[];
    busy: boolean;
    testid: string;
}>();
const emit = defineEmits<{ add: [userId: string] }>();

const selected = ref('');
const fieldId = useId();
const options = computed(() => props.staff.filter((person) => !props.taken.includes(person.id)));
</script>

<template>
    <div class="mt-2" :data-testid="testid">
        <p
            v-if="options.length === 0"
            class="text-[11.5px]"
            :style="{ color: 'var(--ds-text-muted)' }"
        >
            {{ everyone }}
        </p>
        <form
            v-else
            class="flex flex-wrap items-end gap-2"
            @submit.prevent="selected && emit('add', selected)"
        >
            <div class="min-w-[200px] flex-1">
                <label
                    :for="fieldId"
                    class="mb-1 block text-[11px] font-semibold"
                    :style="{ color: 'var(--ds-text-secondary)' }"
                    >{{ label }}</label
                >
                <select
                    :id="fieldId"
                    v-model="selected"
                    class="min-h-9 w-full rounded-md border px-2.5 text-[12.5px]"
                    :style="{
                        background: 'var(--ds-panel-bg)',
                        borderColor: 'var(--ds-border-strong)',
                        color: 'var(--ds-text-primary)',
                    }"
                >
                    <option value="" disabled>{{ placeholder }}</option>
                    <option v-for="person in options" :key="person.id" :value="person.id">
                        {{ person.name }} · {{ person.email }}
                    </option>
                </select>
            </div>
            <button
                type="submit"
                class="min-h-9 rounded-md px-3 text-[12px] font-semibold disabled:opacity-50"
                :style="{ background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' }"
                :disabled="busy || selected === ''"
            >
                {{ button }}
            </button>
        </form>
    </div>
</template>
