<script setup lang="ts">
// Doc 17 FR-09, section 8: saved investigations, with how many entries are new since the last look.
import { ref } from 'vue';
import AuditDialog from '../../../Components/Audit/AuditDialog.vue';
import AuditShell from '../../../Components/Audit/AuditShell.vue';
import {
    copy,
    door,
    fieldErrors,
    number,
    type Answer,
    type Filters,
    type PageProps,
} from '../../../Components/Audit/audit';
import { auditTabs } from '../../../Components/Audit/tabs';

type Investigation = {
    id: string;
    name: string;
    filters: Filters;
    shared: boolean;
    mine: boolean;
    owner: string | null;
    created_at: string;
    last_viewed_at: string | null;
    new_entries: number | null;
};
const props = defineProps<PageProps & { items: Investigation[] }>();
const i = copy(props.t, 'investigations');
const c = copy(props.t, 'common');
const l = copy(props.t, 'log');

const items = ref<Investigation[]>(props.items);
const error = ref('');
const renaming = ref<Investigation | null>(null);
const deleting = ref<Investigation | null>(null);
const name = ref('');
const CAP = 1000;

function news(item: Investigation): string {
    if (item.new_entries === null) return i('never');
    if (item.new_entries === 0) return i('no_new');
    if (item.new_entries === 1) return i('new_one');
    return i(item.new_entries >= CAP ? 'new_capped' : 'new', { count: number(item.new_entries) });
}
/** The saved question in words: "Module: Roles and permissions · From: 2026-10-01". */
function summary(filters: Filters): string {
    const module = copy(props.t, 'module');
    const words = Object.entries(filters).map(([key, value]) => {
        const label = l(
            ({ actions: 'action', module: 'action', actor: 'who' } as Record<string, string>)[
                key
            ] ?? key,
        );
        const text =
            key === 'module'
                ? l('whole_module', { module: module(String(value)) })
                : key === 'actions'
                  ? l('actions_chosen', { count: (value as string[]).length })
                  : key === 'visibility'
                    ? l(value === 'high' ? 'only_high' : 'only_standard')
                    : key === 'has_reason'
                      ? l(value ? 'yes' : 'no')
                      : key === 'object_type'
                        ? copy(props.t, 'object')(String(value)) || String(value)
                        : String(value);
        return `${label}: ${text}`;
    });
    return words.length ? words.join(' · ') : i('no_filters');
}
function take(answer: Answer): boolean {
    error.value = answer.ok ? '' : (Object.values(fieldErrors(answer))[0] ?? c('error'));
    if (answer.ok) items.value = answer.json.items as Investigation[];
    return answer.ok;
}
async function share(item: Investigation): Promise<void> {
    take(
        await door('POST', `/admin/audit/investigations/${item.id}/share`, {
            shared: !item.shared,
        }),
    );
}
async function rename(): Promise<void> {
    if (
        renaming.value &&
        take(
            await door('POST', `/admin/audit/investigations/${renaming.value.id}/name`, {
                name: name.value,
            }),
        )
    )
        renaming.value = null;
}
async function remove(): Promise<void> {
    if (
        deleting.value &&
        take(await door('DELETE', `/admin/audit/investigations/${deleting.value.id}`))
    )
        deleting.value = null;
}
</script>

<template>
    <AuditShell
        :t="t"
        :tabs="auditTabs(t, can)"
        active="investigations"
        :title="i('title')"
        :sub="i('sub')"
        :breaks="breaks"
    >
        <p v-if="error" class="bo-refuse" role="alert">{{ error }}</p>
        <div v-if="items.length === 0" class="au-card bo-empty" data-testid="investigations-empty">
            <b>{{ i('empty') }}</b>
            <span>{{ i('empty_hint') }}</span>
            <a class="bo-btn" href="/admin/audit/log">{{ i('go') }}</a>
        </div>
        <div v-else class="au-card au-scroll">
            <table class="au-table" data-testid="investigations">
                <caption class="sr-only">
                    {{
                        i('table')
                    }}
                </caption>
                <thead>
                    <tr>
                        <th scope="col">{{ i('name') }}</th>
                        <th scope="col">{{ i('filters') }}</th>
                        <th scope="col">{{ i('owner') }}</th>
                        <th scope="col">
                            <span class="sr-only">{{ l('details') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in items" :key="item.id" :data-investigation="item.name">
                        <th scope="row">
                            <a :href="'/admin/audit/log?investigation=' + item.id">{{
                                item.name
                            }}</a>
                            <p
                                class="au-plain"
                                :class="item.new_entries ? '' : 'au-muted'"
                                data-testid="new-entries"
                            >
                                {{ news(item) }}
                            </p>
                        </th>
                        <td>{{ summary(item.filters) }}</td>
                        <td>
                            {{ item.mine ? i('mine') : item.owner }}
                            <span class="bo-chip">{{
                                item.shared ? i('shared') : i('personal')
                            }}</span>
                        </td>
                        <td>
                            <div class="au-row">
                                <a
                                    v-if="can['audit.export']"
                                    class="bo-btn sm"
                                    :href="
                                        '/admin/audit/exports?source=investigation&investigation=' +
                                        item.id
                                    "
                                    >{{ i('export') }}</a
                                >
                                <template v-if="item.mine">
                                    <button
                                        type="button"
                                        class="bo-btn sm"
                                        @click="((renaming = item), (name = item.name))"
                                    >
                                        {{ i('rename') }}
                                    </button>
                                    <button
                                        type="button"
                                        class="bo-btn sm"
                                        data-testid="share"
                                        @click="share(item)"
                                    >
                                        {{ item.shared ? i('unshare') : i('share') }}
                                    </button>
                                    <button
                                        type="button"
                                        class="bo-btn sm"
                                        data-testid="delete"
                                        @click="deleting = item"
                                    >
                                        {{ i('delete') }}
                                    </button>
                                </template>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <AuditDialog
            v-if="renaming"
            :title="i('rename')"
            :close-label="c('cancel')"
            @close="renaming = null"
        >
            <form class="au-form" @submit.prevent="rename">
                <label class="au-field">
                    <span>{{ i('name') }}</span>
                    <input v-model="name" type="text" required minlength="2" maxlength="120" />
                </label>
                <footer>
                    <button type="submit" class="bo-btn p">{{ c('save') }}</button>
                </footer>
            </form>
        </AuditDialog>
        <AuditDialog
            v-if="deleting"
            :title="i('delete_title')"
            :close-label="c('cancel')"
            @close="deleting = null"
        >
            <p>
                <b>{{ deleting.name }}</b>
            </p>
            <p>{{ i('delete_body') }}</p>
            <footer>
                <button
                    type="button"
                    class="bo-btn danger"
                    data-testid="delete-confirm"
                    @click="remove"
                >
                    {{ i('delete') }}
                </button>
            </footer>
        </AuditDialog>
    </AuditShell>
</template>
