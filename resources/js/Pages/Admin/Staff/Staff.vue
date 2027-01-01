<script setup lang="ts">
// ADR 0022 (owner ruling): Backoffice → People → Users. No frozen frame draws this screen,
// so it is assembled from what the RBAC frames already use: their shell, list, dialog and
// tokens. Unlock, disable, role change and clearing two-factor (drawn in B7-S04 §B, Doc 02
// FR-08) call the doors that already existed.
import { computed, nextTick, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import BackofficeShell from '../../../Components/Rbac/BackofficeShell.vue';

type Status = 'active' | 'invited' | 'locked' | 'disabled';
interface RoleOption {
    id: string;
    name: string;
    color: string;
    assignable: boolean;
}
interface Person {
    id: string;
    name: string;
    email: string;
    locale: string | null;
    role: RoleOption | null;
    status: Status;
    is_self: boolean;
    can_clear_two_factor: boolean;
}
const props = defineProps<{
    can: Record<string, boolean>;
    copy: Record<string, string>;
    chrome: Record<string, string>;
    initials: string;
    people: Person[];
    roles: RoleOption[];
    languages: string[];
    next_url: string | null;
    first_page: boolean;
}>();

const chromeProps = computed(() => ({
    tenantLogo: props.chrome.tenant_logo ?? '',
    search: props.chrome.search ?? '',
    notifications: props.chrome.notifications ?? '',
    online: props.chrome.online ?? '',
    backoffice: props.chrome.backoffice ?? '',
    people: props.chrome.people ?? '',
    users: props.chrome.users ?? '',
    roles: props.chrome.roles ?? '',
}));
const assignable = computed(() => props.roles.filter((role) => role.assignable));

type DialogKind = 'add' | 'role' | 'disable' | 'clear2fa';
const dialog = ref<DialogKind | null>(null);
const target = ref<Person | null>(null);
const form = ref({ name: '', email: '', locale: '', role_id: '' });
const typedName = ref('');
const errors = ref<Record<string, string>>({});
const problem = ref('');
const notice = ref('');
const showNextStep = ref(false);
const busy = ref(false);
const panel = ref<HTMLElement | null>(null);
let opener: HTMLElement | null = null;

const statusStyle: Record<Status, Record<string, string>> = {
    active: { background: 'var(--ds-status-open-bg)', color: 'var(--ds-status-open-fg)' },
    invited: { background: 'var(--ds-status-new-bg)', color: 'var(--ds-status-new-fg)' },
    locked: { background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' },
    disabled: { background: 'var(--ds-status-closed-bg)', color: 'var(--ds-status-closed-fg)' },
};

function text(key: string, person?: string): string {
    return (props.copy[key] ?? '').replaceAll(':name', person ?? '');
}
const titleKey: Record<DialogKind, string> = {
    add: 'add_title',
    role: 'role_title',
    disable: 'disable_title',
    clear2fa: 'clear_2fa_title',
};
const dialogTitle = computed(() =>
    dialog.value ? text(titleKey[dialog.value], target.value?.name) : '',
);
/** What keeps the dialog's main button off: no role chosen, or (FR-08) the name not typed yet. */
const incomplete = computed(() =>
    dialog.value === 'clear2fa'
        ? typedName.value !== target.value?.name
        : dialog.value !== 'disable' && form.value.role_id === '',
);

async function open(kind: DialogKind, person: Person | null = null): Promise<void> {
    opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    dialog.value = kind;
    target.value = person;
    errors.value = {};
    problem.value = '';
    typedName.value = '';
    form.value = {
        name: '',
        email: '',
        locale: props.languages[0] ?? '',
        role_id: kind === 'role' && person?.role?.assignable ? person.role.id : '',
    };
    await nextTick();
    panel.value?.querySelector<HTMLElement>('input, select, button')?.focus();
}
function close(): void {
    dialog.value = null;
    target.value = null;
    opener?.focus();
}
/** Keep Tab inside the open dialog. */
function trapTab(event: KeyboardEvent): void {
    const items = [
        ...(panel.value?.querySelectorAll<HTMLElement>('input, select, button') ?? []),
    ].filter((item) => !item.hasAttribute('disabled'));
    const first = items[0];
    const last = items[items.length - 1];
    if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last?.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first?.focus();
    }
}

interface Problem {
    detail?: string;
    errors?: Record<string, string[]>;
    invitation_sent?: boolean;
}
async function send(
    method: 'POST' | 'PUT' | 'DELETE',
    url: string,
    body: Record<string, string> = {},
): Promise<Problem | null> {
    busy.value = true;
    notice.value = '';
    problem.value = '';
    errors.value = {};
    showNextStep.value = false;
    try {
        const response = await fetch(url, {
            method,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(body),
        });
        const answer = (await response.json().catch(() => ({}))) as Problem;
        if (response.ok) return answer;
        errors.value = Object.fromEntries(
            Object.entries(answer.errors ?? {}).map(([field, list]) => [field, list[0] ?? '']),
        );
        if (Object.keys(errors.value).length === 0) problem.value = answer.detail || text('failed');
    } catch {
        problem.value = text('failed');
    } finally {
        busy.value = false;
    }
    return null;
}
function finish(message: string): void {
    if (dialog.value) close();
    notice.value = message;
    router.reload();
}

async function submitAdd(): Promise<void> {
    const name = form.value.name;
    const answer = await send('POST', '/api/staff/admin/users', form.value);
    if (!answer) return;
    finish(text(answer.invitation_sent ? 'done_added' : 'done_added_no_mail', name));
    showNextStep.value = true;
}
async function submitRole(): Promise<void> {
    const person = target.value;
    if (!person) return;
    // The same role again is not a change; the door would have nothing to record.
    if (form.value.role_id === person.role?.id) return close();
    if (
        await send('PUT', `/api/staff/admin/users/${person.id}/role`, {
            role_id: form.value.role_id,
        })
    )
        finish(text('done_role', person.name));
}
async function submitDisable(): Promise<void> {
    const person = target.value;
    if (person && (await send('POST', `/api/staff/admin/users/${person.id}/disable`)))
        finish(text('done_disabled', person.name));
}
async function submitClear2fa(): Promise<void> {
    const person = target.value;
    if (
        person &&
        (await send('DELETE', `/api/staff/admin/users/${person.id}/two-factor`, {
            confirm_name: typedName.value,
        }))
    )
        finish(text('done_2fa', person.name));
}
function submit(): Promise<void> | void {
    if (dialog.value === 'add') return submitAdd();
    if (dialog.value === 'role') return submitRole();
    if (dialog.value === 'disable') return submitDisable();
    return submitClear2fa();
}
async function resend(person: Person): Promise<void> {
    if (await send('POST', `/api/staff/admin/users/${person.id}/invitation`))
        finish(text('done_resent', person.name));
}
async function unlock(person: Person): Promise<void> {
    if (await send('POST', `/api/staff/admin/users/${person.id}/unlock`))
        finish(text('done_unlocked', person.name));
}

const field = 'min-h-10 w-full rounded-md border px-3 text-[13px]';
const fieldStyle = {
    background: 'var(--ds-panel-bg)',
    borderColor: 'var(--ds-border-strong)',
    color: 'var(--ds-text-primary)',
};
const rowButton =
    'min-h-9 rounded-md px-2 text-[12px] font-medium underline-offset-2 hover:underline disabled:opacity-50';
</script>

<template>
    <BackofficeShell
        :title="text('title')"
        :breadcrumb="text('breadcrumb')"
        permission-chip="admin.users.manage"
        :chrome="chromeProps"
        :initials="initials"
        active="users"
    >
        <div class="mt-3">
            <button
                type="button"
                class="min-h-9 rounded-md px-3.5 text-[12.5px] font-semibold"
                :style="{ background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' }"
                data-testid="staff-add"
                @click="open('add')"
            >
                {{ text('add') }}
            </button>
        </div>

        <div role="status" data-testid="staff-notice">
            <div
                v-if="notice"
                class="mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]"
                :style="{
                    background: 'var(--ds-panel-soft)',
                    borderColor: 'var(--ds-border)',
                    color: 'var(--ds-text-primary)',
                }"
            >
                {{ notice }}
                <template v-if="showNextStep">
                    {{ text('next_step') }}
                    <a href="/admin/organization" class="font-semibold underline">{{
                        text('open_organization')
                    }}</a>
                </template>
            </div>
        </div>
        <div
            v-if="problem && !dialog"
            role="alert"
            class="mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]"
            :style="{
                background: 'var(--ds-danger-bg)',
                borderColor: 'var(--ds-danger-border)',
                color: 'var(--ds-danger-strong)',
            }"
        >
            {{ problem }}
        </div>

        <ul
            class="mt-3 overflow-hidden rounded-lg border"
            :style="{ background: 'var(--ds-panel-bg)', borderColor: 'var(--ds-border)' }"
            :aria-label="text('title')"
        >
            <li v-if="people.length === 0" class="px-3.5 py-3 text-[12.5px]">
                {{ text('empty') }}
            </li>
            <li
                v-for="person in people"
                :key="person.id"
                class="flex flex-wrap items-center gap-x-4 gap-y-1.5 border-b px-3.5 py-2.5 text-[12.5px] last:border-b-0"
                :style="{ borderColor: 'var(--ds-border-soft)' }"
                :data-staff-row="person.email"
            >
                <div class="min-w-[200px] flex-1">
                    <div class="font-semibold">
                        {{ person.name }}
                        <span
                            v-if="person.is_self"
                            class="font-normal"
                            :style="{ color: 'var(--ds-text-muted)' }"
                            >({{ text('you') }})</span
                        >
                    </div>
                    <div class="break-all" :style="{ color: 'var(--ds-text-muted)' }">
                        {{ person.email }}
                    </div>
                </div>
                <div class="w-[130px]">{{ person.role?.name ?? text('no_role') }}</div>
                <div class="w-[70px]" :style="{ color: 'var(--ds-text-muted)' }">
                    {{ person.locale ? text(`lang_${person.locale}`) : '—' }}
                </div>
                <div class="w-[170px]">
                    <span
                        class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold"
                        :style="statusStyle[person.status]"
                        >{{ text(`status_${person.status}`) }}</span
                    >
                </div>
                <div class="flex w-full flex-wrap justify-start gap-1 lg:w-[300px] lg:justify-end">
                    <button
                        v-if="person.status === 'invited'"
                        type="button"
                        :class="rowButton"
                        :disabled="busy"
                        :aria-label="`${text('resend')}: ${person.name}`"
                        data-action="resend"
                        @click="resend(person)"
                    >
                        {{ text('resend') }}
                    </button>
                    <button
                        v-if="person.status === 'locked'"
                        type="button"
                        :class="rowButton"
                        :disabled="busy"
                        :aria-label="`${text('unlock')}: ${person.name}`"
                        data-action="unlock"
                        @click="unlock(person)"
                    >
                        {{ text('unlock') }}
                    </button>
                    <button
                        v-if="person.status !== 'disabled' && !person.is_self"
                        type="button"
                        :class="rowButton"
                        :disabled="busy"
                        :aria-label="`${text('change_role')}: ${person.name}`"
                        data-action="role"
                        @click="open('role', person)"
                    >
                        {{ text('change_role') }}
                    </button>
                    <button
                        v-if="person.can_clear_two_factor"
                        type="button"
                        :class="rowButton"
                        :style="{ color: 'var(--ds-danger-text)' }"
                        :disabled="busy"
                        :aria-label="`${text('clear_2fa')}: ${person.name}`"
                        data-action="clear-2fa"
                        @click="open('clear2fa', person)"
                    >
                        {{ text('clear_2fa') }}
                    </button>
                    <button
                        v-if="
                            can['admin.users.disable'] &&
                            person.status !== 'disabled' &&
                            !person.is_self
                        "
                        type="button"
                        :class="rowButton"
                        :style="{ color: 'var(--ds-danger-text)' }"
                        :disabled="busy"
                        :aria-label="`${text('disable')}: ${person.name}`"
                        data-action="disable"
                        @click="open('disable', person)"
                    >
                        {{ text('disable') }}
                    </button>
                </div>
            </li>
        </ul>
        <nav
            v-if="next_url || !first_page"
            class="mt-3 flex gap-4 text-[12.5px]"
            :aria-label="text('title')"
        >
            <a v-if="!first_page" href="/admin/staff" class="underline">{{ text('newer') }}</a>
            <a v-if="next_url" :href="next_url" class="underline">{{ text('older') }}</a>
        </nav>

        <div
            v-if="dialog"
            class="fixed inset-0 z-10 flex items-center justify-center p-4"
            style="background: rgba(0, 0, 0, 0.4)"
            role="dialog"
            aria-modal="true"
            :aria-label="dialogTitle"
            @keydown.esc="close"
            @keydown.tab="trapTab"
        >
            <div
                ref="panel"
                class="max-h-full w-full max-w-md overflow-y-auto rounded-lg border p-4"
                :style="{ background: 'var(--ds-panel-bg)', borderColor: 'var(--ds-border)' }"
            >
                <h2 class="text-[14px] font-semibold">{{ dialogTitle }}</h2>
                <p
                    v-if="dialog !== 'role'"
                    class="mt-1.5 text-[12px]"
                    :style="{ color: 'var(--ds-text-muted)' }"
                >
                    {{
                        text(
                            dialog === 'add'
                                ? 'add_hint'
                                : dialog === 'disable'
                                  ? 'disable_body'
                                  : 'clear_2fa_body',
                        )
                    }}
                </p>
                <p
                    v-if="dialog === 'clear2fa'"
                    class="mt-1.5 text-[12px]"
                    :style="{ color: 'var(--ds-text-muted)' }"
                >
                    {{ text('clear_2fa_body_more') }}
                </p>
                <form
                    class="mt-3 flex flex-col gap-3 text-[12px]"
                    novalidate
                    @submit.prevent="submit"
                >
                    <template v-if="dialog === 'add'">
                        <div v-for="key in ['name', 'email'] as const" :key="key">
                            <label :for="`staff-${key}`" class="mb-1 block font-semibold">{{
                                text(`field_${key}`)
                            }}</label>
                            <input
                                :id="`staff-${key}`"
                                v-model="form[key]"
                                :type="key === 'email' ? 'email' : 'text'"
                                autocomplete="off"
                                :class="field"
                                :style="fieldStyle"
                                :aria-invalid="Boolean(errors[key])"
                                :aria-describedby="errors[key] ? `staff-${key}-error` : undefined"
                            />
                            <p
                                v-if="errors[key]"
                                :id="`staff-${key}-error`"
                                class="mt-1"
                                :style="{ color: 'var(--ds-danger-text)' }"
                            >
                                {{ errors[key] }}
                            </p>
                        </div>
                        <div>
                            <label for="staff-locale" class="mb-1 block font-semibold">{{
                                text('field_language')
                            }}</label>
                            <select
                                id="staff-locale"
                                v-model="form.locale"
                                :class="field"
                                :style="fieldStyle"
                            >
                                <option v-for="lang in languages" :key="lang" :value="lang">
                                    {{ text(`lang_${lang}`) }}
                                </option>
                            </select>
                        </div>
                    </template>
                    <div v-if="dialog === 'clear2fa'">
                        <label for="staff-confirm-name" class="mb-1 block font-semibold">{{
                            text('clear_2fa_type', target?.name)
                        }}</label>
                        <input
                            id="staff-confirm-name"
                            v-model="typedName"
                            type="text"
                            autocomplete="off"
                            spellcheck="false"
                            :class="field"
                            :style="fieldStyle"
                            :aria-invalid="Boolean(errors.confirm_name)"
                            :aria-describedby="
                                errors.confirm_name ? 'staff-confirm-name-error' : undefined
                            "
                        />
                        <p
                            v-if="errors.confirm_name"
                            id="staff-confirm-name-error"
                            class="mt-1"
                            :style="{ color: 'var(--ds-danger-text)' }"
                        >
                            {{ errors.confirm_name }}
                        </p>
                    </div>
                    <div v-if="dialog === 'add' || dialog === 'role'">
                        <label for="staff-role" class="mb-1 block font-semibold">{{
                            text('field_role')
                        }}</label>
                        <select
                            id="staff-role"
                            v-model="form.role_id"
                            :class="field"
                            :style="fieldStyle"
                            aria-describedby="staff-role-hint"
                        >
                            <option value="" disabled>{{ text('choose_role') }}</option>
                            <option v-for="role in assignable" :key="role.id" :value="role.id">
                                {{ role.name }}
                            </option>
                        </select>
                        <p
                            id="staff-role-hint"
                            class="mt-1"
                            :style="{ color: 'var(--ds-text-muted)' }"
                        >
                            {{ text('role_hint') }}
                        </p>
                        <p v-if="errors.role_id" :style="{ color: 'var(--ds-danger-text)' }">
                            {{ errors.role_id }}
                        </p>
                    </div>
                    <p v-if="problem" role="alert" :style="{ color: 'var(--ds-danger-text)' }">
                        {{ problem }}
                    </p>
                    <div class="flex flex-wrap justify-end gap-2">
                        <button
                            type="button"
                            class="min-h-9 rounded-md border px-3"
                            :style="{ borderColor: 'var(--ds-border-strong)' }"
                            @click="close"
                        >
                            {{ text('cancel') }}
                        </button>
                        <button
                            type="submit"
                            class="min-h-9 rounded-md px-3 font-semibold disabled:opacity-50"
                            :style="{
                                background:
                                    dialog === 'disable' || dialog === 'clear2fa'
                                        ? 'var(--ds-danger-text)'
                                        : 'var(--ds-accent)',
                                color: 'var(--ds-accent-contrast)',
                            }"
                            :disabled="busy || incomplete"
                            data-testid="staff-submit"
                        >
                            {{
                                busy
                                    ? text('sending')
                                    : dialog === 'add'
                                      ? text('send')
                                      : dialog === 'role'
                                        ? text('role_save')
                                        : dialog === 'disable'
                                          ? text('disable_confirm', target?.name)
                                          : text('clear_2fa')
                            }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </BackofficeShell>
</template>
