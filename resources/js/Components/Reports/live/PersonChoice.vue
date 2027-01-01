<script setup lang="ts">
// The list of people in "Reassign" and "Pull in": a search box over plain radio buttons, so arrow keys and a screen
// reader need nothing special. Somebody who cannot be chosen stays in the list and says why.
import { useWords } from './words';

export type Person = {
    id: string;
    name: string;
    status: string;
    load: number;
    capacity: number;
    note: string;
    off: boolean;
};
defineProps<{
    people: Person[];
    label: string;
    search: string;
    nobody: string;
    loading: boolean;
}>();
const chosen = defineModel<string | null>({ required: true });
const words = defineModel<string>('words', { required: true });
const { say, initials } = useWords();
</script>

<template>
    <fieldset class="lf-people">
        <legend>{{ label }}</legend>
        <label class="lf-find">
            <span aria-hidden="true">⌕</span>
            <span class="sr-only">{{ search }}</span>
            <input
                v-model="words"
                type="search"
                :placeholder="search"
                autocomplete="off"
                data-testid="person-search"
            />
        </label>
        <div class="lf-people-l">
            <div v-if="loading" class="lf-bones" aria-hidden="true">
                <span v-for="n in 3" :key="n" class="lf-bone row"></span>
            </div>
            <p v-else-if="people.length === 0" class="lf-none pad" role="status">{{ nobody }}</p>
            <template v-else>
                <label
                    v-for="person in people"
                    :key="person.id"
                    class="lf-person"
                    :class="{ on: chosen === person.id, off: person.off }"
                    :data-person="person.name"
                >
                    <input
                        v-model="chosen"
                        type="radio"
                        name="lf-person"
                        :value="person.id"
                        :disabled="person.off"
                    />
                    <span class="lf-face" aria-hidden="true">{{ initials(person.name) }}</span>
                    <span class="lf-atext">
                        <b>{{ person.name }}</b>
                        <span
                            ><span :class="`lf-dot ${person.status}`" aria-hidden="true"></span
                            >{{ say(`agents.${person.status}_pill`) }} · {{ person.note }}</span
                        >
                    </span>
                    <span class="mono"
                        ><span aria-hidden="true">{{ person.load }}/{{ person.capacity }}</span
                        ><span class="sr-only">{{
                            say('agents.load_words', {
                                load: person.load,
                                capacity: person.capacity,
                            })
                        }}</span></span
                    >
                </label>
            </template>
        </div>
    </fieldset>
</template>
