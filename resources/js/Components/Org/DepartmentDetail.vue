<script setup lang="ts">
// B5-J03: a department's own fields, who was given access to it (ADR 0022), and the danger zone.
import { computed, inject, ref, useId, watch } from 'vue';
import AddPerson from './AddPerson.vue';
import { ORG, type Dept } from './types';

const props = defineProps<{ dept: Dept; place: number }>();
const org = inject(ORG)!;
const { t, tr } = org;
const id = useId();
const at = computed(() => 'department:' + props.dept.id);
const mayEdit = computed(() => org.can['org.departments.manage'] === true);

const fresh = () => ({
    en: props.dept.name.en ?? '',
    am: props.dept.name.am ?? '',
    slug: props.dept.slug,
    description: props.dept.description ?? '',
    defaultQueue: props.dept.default_queue_id ?? '',
    active: props.dept.is_active,
});
const form = ref(fresh());
// A save, or somebody else's version after "Reload theirs", fills the fields again.
watch(
    () => props.dept.updated_at,
    () => (form.value = fresh()),
);
/** EC-10: only a live queue of this department can be its default. */
const ownQueues = computed(() =>
    org.queues.value.filter((q) => q.department_id === props.dept.id && q.is_active),
);
const changes = computed(() => {
    const now = form.value;
    const was = fresh();
    const out: Record<string, unknown> = {};
    if (now.en !== was.en || now.am !== was.am) {
        const name: Record<string, string> = { ...props.dept.name, en: now.en, am: now.am.trim() };
        if (name.am === '') delete name.am;
        out.name = name;
    }
    if (now.slug !== was.slug) out.slug = now.slug;
    if (now.description !== was.description) out.description = now.description || null;
    if (now.defaultQueue !== was.defaultQueue && now.defaultQueue !== '')
        out.default_queue_id = now.defaultQueue;
    if (now.active !== was.active) out.is_active = now.active;
    return out;
});
const people = computed(
    () => props.dept.people.map((person) => person.name).join(', ') || t.add.nobody,
);
const changed = computed(() => Object.keys(changes.value).length > 0);
const hours = computed(() => {
    const { own, open, close } = props.dept.hours;
    const always = open === '00:00' && close === '24:00';
    const time = always ? t.departments.hours_always : `${open}–${close}`;
    return tr(own ? t.departments.hours_override : t.departments.hours_shared, { window: time });
});
</script>

<template>
    <div class="og-card og-pad" :data-department-detail="dept.slug">
        <form class="og-form" @submit.prevent="void org.saveDepartment(dept, changes, at)">
            <label class="og-field">
                <span>{{ t.departments.name_en }}</span>
                <input
                    v-model="form.en"
                    class="og-in"
                    required
                    maxlength="120"
                    :disabled="!mayEdit"
                    data-testid="dept-name"
                />
            </label>
            <label class="og-field">
                <span>{{ t.departments.name_am }}</span>
                <input v-model="form.am" class="og-in" maxlength="120" :disabled="!mayEdit" />
            </label>
            <label class="og-field">
                <span>{{ t.departments.slug }}</span>
                <input
                    v-model="form.slug"
                    class="og-in mono"
                    required
                    maxlength="60"
                    pattern="[a-z0-9]+(-[a-z0-9]+)*"
                    :aria-describedby="id + 's'"
                    :disabled="!mayEdit"
                    data-testid="dept-slug"
                />
                <small :id="id + 's'">{{ t.departments.slug_hint }}</small>
            </label>
            <div class="og-field">
                <span>{{ t.departments.place }}</span>
                <p class="og-fixed">
                    {{ tr(t.departments.place_of, { n: place, of: org.departments.value.length }) }}
                </p>
            </div>
            <label class="og-field wide">
                <span>{{ t.departments.description }}</span>
                <textarea
                    v-model="form.description"
                    class="og-in"
                    rows="2"
                    maxlength="500"
                    :disabled="!mayEdit"
                ></textarea>
            </label>
            <label class="og-field">
                <span>{{ t.departments.default_queue }}</span>
                <select
                    v-model="form.defaultQueue"
                    class="og-in"
                    :disabled="!mayEdit"
                    data-testid="dept-default-queue"
                >
                    <option value="" disabled>{{ t.departments.choose_queue }}</option>
                    <option v-for="queue in ownQueues" :key="queue.id" :value="queue.id">
                        {{ queue.name }}
                    </option>
                </select>
            </label>
            <div class="og-field">
                <span>{{ t.departments.hours }}</span>
                <p class="og-fixed" data-testid="dept-hours-ref">
                    {{ hours }}
                    <!-- The calendar itself is Doc 12's: it is changed on its own page. -->
                    <a class="og-link" href="/admin/workflow/hours">{{
                        t.departments.hours_change
                    }}</a>
                </p>
            </div>
            <label class="og-check wide">
                <input v-model="form.active" type="checkbox" :disabled="!mayEdit" />
                <span>{{ t.departments.active }}</span>
            </label>
            <div v-if="mayEdit" class="og-acts wide">
                <button
                    type="submit"
                    class="og-btn p"
                    :disabled="!changed || org.busy.value"
                    data-testid="dept-save"
                >
                    {{ t.save }}
                </button>
                <p v-if="org.failed.value?.at === at" role="alert" class="og-error">
                    {{ org.failed.value.text }}
                </p>
            </div>
        </form>

        <div class="og-part" :data-department-people="dept.slug">
            <h3 class="og-h">{{ t.add.department_people }}</h3>
            <p>{{ people }}</p>
            <AddPerson
                v-if="mayEdit"
                :label="tr(t.add.to_department, { name: dept.label })"
                :placeholder="t.add.choose"
                :button="t.add.button"
                :everyone="t.add.everyone"
                :staff="org.staff.value"
                :taken="dept.people.map((p) => p.id)"
                :busy="org.busy.value"
                testid="dept-add-person"
                @add="void org.addPerson('department', dept.id, $event)"
            />
            <p v-if="org.failed.value?.at === 'add:' + dept.id" role="alert" class="og-error">
                {{ t.add.failed }}
            </p>
        </div>

        <div v-if="mayEdit" class="og-part">
            <h3 class="og-h danger">{{ t.departments.danger }}</h3>
            <div class="og-danger">
                <div>
                    <b>{{ dept.is_active ? t.departments.deactivate : t.departments.activate }}</b>
                    <p>
                        {{
                            dept.is_active
                                ? t.departments.deactivate_hint
                                : t.departments.activate_hint
                        }}
                    </p>
                </div>
                <button
                    type="button"
                    class="og-btn"
                    :disabled="org.busy.value"
                    data-testid="dept-active-toggle"
                    @click="void org.saveDepartment(dept, { is_active: !dept.is_active }, at)"
                >
                    {{ dept.is_active ? t.departments.deactivate : t.departments.activate }}
                </button>
            </div>
            <div class="og-danger red" data-testid="dept-danger-delete">
                <div>
                    <b>{{ t.departments.delete }}</b>
                    <p>{{ t.departments.delete_hint }}</p>
                </div>
                <a
                    class="og-btn danger"
                    :href="'/admin/organization/departments/' + dept.id + '/delete-wizard'"
                    >{{ t.departments.delete_button }}</a
                >
            </div>
        </div>
    </div>
</template>
