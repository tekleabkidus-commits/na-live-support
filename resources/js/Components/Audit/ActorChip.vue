<script setup lang="ts">
// Doc 17 section 9: who acted, with a sign for the kind of actor; "System for Sara" when the
// system worked for a person (BR-05). The sign repeats the word, so a screen reader skips it.
import { computed } from 'vue';
import { copy, type Actor, type Copy } from './audit';

const props = defineProps<{ actor: Actor; behalf?: Actor | null; t: Copy }>();
const a = copy(props.t, 'actor');

const SIGNS: Record<string, string> = {
    staff: '●',
    system: '⚙\uFE0E',
    ai: '✦',
    api_key: '⌘',
    customer: '○',
    platform_admin: '▲',
};
const kind = computed(() => a(props.actor.type) || a('unknown'));
const name = computed(() => props.actor.label ?? kind.value);
</script>

<template>
    <span class="au-actor" :data-actor="actor.type">
        <span class="au-actor-sign" aria-hidden="true">{{ SIGNS[actor.type] ?? '?' }}</span>
        <span
            ><b>{{ name }}</b
            ><span v-if="actor.type !== 'staff' && name !== kind" class="au-muted">
                {{ ` · ${kind}` }}</span
            ><span v-if="behalf" class="au-muted">
                {{ ` ${a('for', { name: behalf.label ?? a('unknown') })}` }}</span
            ></span
        >
    </span>
</template>
