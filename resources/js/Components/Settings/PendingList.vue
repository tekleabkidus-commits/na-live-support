<script setup lang="ts">
// Doc 16 SEC-01, Doc 03 T-06: the changes that wait for a second person. The one who asked can
// take theirs back; somebody else with the same right agrees or says no.
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { ask, choice, text, type Texts } from './screens';

export interface Pending {
    id: string;
    action: string;
    text: string;
    by: string;
    own: boolean;
    may: boolean;
}
const props = defineProps<{ pending: Pending[]; words: Texts; shell: Texts; base: string }>();
const w = (key: string): string => text(props.words, 'pending.' + key);
const busy = ref('');
const said = ref('');
const problem = ref('');

async function decide(id: string, decision: 'approved' | 'rejected' | 'withdrawn'): Promise<void> {
    busy.value = id;
    const r = await ask(props.shell, 'POST', `${props.base}/${id}`, { decision });
    busy.value = '';
    problem.value = r.problem;
    said.value = r.ok ? String(r.json.message ?? '') : '';
    router.reload();
}
</script>

<template>
    <section
        v-if="pending.length || said || problem"
        class="set-card pad pend"
        data-testid="pending"
    >
        <h2 v-if="pending.length">{{ choice(w('title'), pending.length) }}</h2>
        <p v-if="said" class="set-good" role="status">{{ said }}</p>
        <p v-if="problem" class="set-bad" role="alert">{{ problem }}</p>
        <div v-for="p in pending" :key="p.id" class="pend-r" :data-testid="'pending-' + p.action">
            <span
                ><b>{{ p.text }}</b
                ><br /><span class="set-muted">{{ p.by }}</span
                ><template v-if="p.own"
                    ><br /><span class="set-muted">{{ w('own') }}</span></template
                ></span
            >
            <span class="set-acts">
                <button
                    v-if="p.own"
                    type="button"
                    class="set-btn sm"
                    :disabled="busy === p.id"
                    @click="decide(p.id, 'withdrawn')"
                >
                    {{ w('withdraw') }}
                </button>
                <template v-if="p.may">
                    <button
                        type="button"
                        class="set-btn sm"
                        :disabled="busy === p.id"
                        data-testid="reject"
                        @click="decide(p.id, 'rejected')"
                    >
                        {{ w('reject') }}
                    </button>
                    <button
                        type="button"
                        class="set-btn sm p"
                        :disabled="busy === p.id"
                        data-testid="approve"
                        @click="decide(p.id, 'approved')"
                    >
                        {{ w('approve') }}
                    </button>
                </template>
            </span>
        </div>
    </section>
</template>

<style>
.pend {
    display: grid;
    gap: 10px;
}
.pend-r {
    display: flex;
    gap: 12px;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    border-block-start: 1px solid var(--ds-border-soft);
    padding-block-start: 10px;
}
</style>
