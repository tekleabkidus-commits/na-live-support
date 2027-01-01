<script setup lang="ts">
// Staff and service accounts by name. The chosen id goes out; the name is asked for once when a
// link or a saved investigation brings only the id.
import { ref, watch } from 'vue';
import PopPicker from './PopPicker.vue';
import { copy, door, type Copy } from './audit';

type Person = { id: string; name: string; machine: boolean };
const props = defineProps<{ modelValue?: string; t: Copy; label: string; empty: string }>();
const emit = defineEmits<{ 'update:modelValue': [id: string | undefined] }>();
const l = copy(props.t, 'log');
const a = copy(props.t, 'actor');

const people = ref<Person[]>([]);
const search = ref('');
const name = ref('');
let timer = 0;

async function find(): Promise<void> {
    const answer = await door('GET', '/admin/audit/people?q=' + encodeURIComponent(search.value));
    people.value = (answer.json.people as Person[] | undefined) ?? [];
}
watch(search, () => {
    window.clearTimeout(timer);
    timer = window.setTimeout(find, 200);
});
watch(
    () => props.modelValue,
    async (id) => {
        if (id === undefined) name.value = '';
        else if (name.value === '') {
            const answer = await door('GET', '/admin/audit/people?id=' + id);
            name.value = (answer.json.people as Person[] | undefined)?.[0]?.name ?? id;
        }
    },
    { immediate: true },
);
function choose(person: Person | null, close: () => void): void {
    name.value = person?.name ?? '';
    emit('update:modelValue', person?.id);
    close();
}
</script>

<template>
    <PopPicker
        v-slot="{ close }"
        :label="label"
        :value="name || empty"
        :chosen="modelValue !== undefined"
        testid="person-picker"
        @open="find"
    >
        <input
            v-model="search"
            type="search"
            class="bo-in"
            :placeholder="l('search_people')"
            :aria-label="l('search_people')"
        />
        <ul>
            <li v-if="modelValue !== undefined">
                <button type="button" @click="choose(null, close)">{{ empty }}</button>
            </li>
            <li v-for="person in people" :key="person.id">
                <button type="button" @click="choose(person, close)">
                    {{ person.name
                    }}<span v-if="person.machine" class="au-muted">{{ a('api_key') }}</span>
                </button>
            </li>
        </ul>
        <p v-if="people.length === 0" class="au-muted" role="status">{{ l('no_people') }}</p>
    </PopPicker>
</template>
