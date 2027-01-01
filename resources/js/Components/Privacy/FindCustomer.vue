<script setup lang="ts">
// A customer by name, number or id. Only customers the viewer may open are found (C-10).
import { ref, useId, watch } from 'vue';
import { copy, door as ask, type Copy } from '../Audit/audit';

export type Found = { id: string; name: string | null; code: string; hint: string | null };

const props = defineProps<{ t: Copy; door: string }>();
const emit = defineEmits<{ choose: [customer: Found] }>();
const e = copy(props.t, 'erasures');
const p = copy(props.t, 'common');
const id = useId();
const words = ref('');
const found = ref<Found[] | null>(null);
const failed = ref(false);
let timer = 0;
let turn = 0;

watch(words, (value) => {
    window.clearTimeout(timer);
    found.value = null;
    failed.value = false;
    const mine = ++turn;
    if (value.trim().length < 2) return;
    timer = window.setTimeout(async () => {
        const answer = await ask('GET', props.door + '?q=' + encodeURIComponent(value.trim()));
        if (mine !== turn) return;
        failed.value = !answer.ok;
        found.value = answer.ok ? (answer.json.items as Found[]) : null;
    }, 250);
});
</script>

<template>
    <div class="au-form">
        <div class="au-field">
            <label :for="id">{{ e('find') }}</label>
            <input
                :id="id"
                v-model="words"
                type="search"
                autocomplete="off"
                :aria-describedby="id + 'h'"
                data-testid="find-customer"
            />
            <span :id="id + 'h'" class="au-muted au-plain">{{ e('find_hint') }}</span>
        </div>
        <p v-if="failed" role="alert" class="au-error">{{ p('error') }}</p>
        <p v-else-if="found?.length === 0" role="status" class="au-muted">{{ e('nobody') }}</p>
        <ul v-else-if="found" class="pv-found" data-testid="found-customers">
            <li v-for="customer in found" :key="customer.id">
                <button type="button" @click="emit('choose', customer)">
                    <b>{{ customer.name ?? p('unknown') }}</b>
                    <span class="au-muted">{{
                        [customer.hint, customer.code].filter(Boolean).join(' · ')
                    }}</span>
                </button>
            </li>
        </ul>
    </div>
</template>

<style>
.pv-found {
    list-style: none;
    margin: 0;
    padding: 0;
    border: 1px solid var(--ds-border);
    border-radius: 8px;
    max-height: 240px;
    overflow: auto;
}
.pv-found li + li {
    border-block-start: 1px solid var(--ds-border-soft);
}
.pv-found button {
    display: flex;
    justify-content: space-between;
    gap: 4px 12px;
    flex-wrap: wrap;
    width: 100%;
    min-height: 40px;
    align-items: center;
    padding: 6px 12px;
    border: 0;
    background: none;
    color: inherit;
    font: inherit;
    text-align: start;
    cursor: pointer;
}
.pv-found button:hover {
    background: var(--ds-row-hover);
}
.pv-code {
    white-space: nowrap;
}
.pv-chosen {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    padding: 8px 12px;
    border: 1px solid var(--ds-border);
    border-radius: 8px;
}
</style>
