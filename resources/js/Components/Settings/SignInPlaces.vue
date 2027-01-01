<script setup lang="ts">
// Doc 16 FR-08 "Security", Doc 02 SEC-05: from which addresses the people of a role may sign in.
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { ask, choice, text, type Texts } from './screens';

export interface PlaceRole {
    id: string;
    name: string;
    people: number;
    places: string[];
    version: number;
}
const props = defineProps<{
    roles: PlaceRole[];
    copy: Texts;
    shell: Texts;
    may: boolean;
    here: string;
}>();
const t = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, key, vars);
const open = ref('');
const draft = ref('');
const problem = ref('');
const note = ref('');
const busy = ref(false);

function edit(role: PlaceRole): void {
    open.value = role.id;
    draft.value = role.places.join('\n');
    problem.value = note.value = '';
}
async function save(role: PlaceRole): Promise<void> {
    busy.value = true;
    const r = await ask(props.shell, 'PUT', `/admin/settings/roles/${role.id}/places`, {
        places: draft.value.split(/[\n,]/),
        version: role.version,
    });
    busy.value = false;
    problem.value = r.problem;
    if (!r.ok) return;
    open.value = '';
    note.value = r.json.state === 'waiting' ? t('waiting') : t('saved', { role: role.name });
    router.reload({ only: ['places', 'pending'] });
}
</script>

<template>
    <section class="set-card pad places" data-testid="places">
        <h2>{{ t('title') }}</h2>
        <p class="set-muted">{{ t('body') }}</p>
        <p v-if="note" class="set-good" role="status">{{ note }}</p>
        <div v-for="role in roles" :key="role.id" class="place" :data-testid="'places-' + role.id">
            <span
                ><b>{{ role.name }}</b
                ><br /><span class="set-muted">{{ choice(t('people'), role.people) }}</span></span
            >
            <div v-if="open === role.id" class="place-e">
                <label
                    >{{ t('label', { role: role.name }) }}
                    <textarea
                        v-model="draft"
                        class="set-in"
                        rows="4"
                        dir="ltr"
                        :aria-invalid="problem !== ''"
                        :aria-describedby="'place-help-' + role.id"
                        data-testid="places-text"
                    />
                </label>
                <p :id="'place-help-' + role.id" class="set-muted">{{ t('help', { here }) }}</p>
                <p v-if="problem" class="set-bad" role="alert" data-testid="places-problem">
                    {{ problem }}
                </p>
                <span class="set-acts">
                    <button
                        type="button"
                        class="set-btn p"
                        :disabled="busy"
                        data-testid="places-save"
                        @click="save(role)"
                    >
                        {{ t('save') }}
                    </button>
                    <button type="button" class="set-btn" @click="open = ''">
                        {{ t('cancel') }}
                    </button>
                </span>
            </div>
            <template v-else>
                <code v-if="role.places.length" dir="ltr">{{ role.places.join(', ') }}</code>
                <span v-else>{{ t('everywhere') }}</span>
                <button
                    v-if="may"
                    type="button"
                    class="set-btn sm"
                    :aria-label="t('edit') + ': ' + role.name"
                    data-testid="places-edit"
                    @click="edit(role)"
                >
                    {{ t('edit') }}
                </button>
            </template>
        </div>
    </section>
</template>

<style scoped>
.place {
    display: grid;
    grid-template-columns: minmax(140px, 1fr) minmax(0, 2fr) auto;
    gap: 12px;
    align-items: start;
    padding-block: 10px;
    border-block-start: 1px solid var(--ds-border-soft);
}
.place-e {
    grid-column: 2 / -1;
    display: grid;
    gap: 8px;
}
.place-e textarea {
    width: 100%;
    display: block;
}
.place code {
    overflow-wrap: anywhere;
}
@media (max-width: 700px) {
    .place {
        grid-template-columns: 1fr;
    }
    .place-e {
        grid-column: 1;
    }
}
</style>
