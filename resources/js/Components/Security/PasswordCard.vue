<script setup lang="ts">
// Doc 02 FR-14/FR-15: change your own password. The server proves the current password, applies
// the company's policy and signs every OTHER session out; this card shows what it answered.
import { computed, ref } from 'vue';
import PasswordField from '../Auth/PasswordField.vue';
import { passwordStrength } from '../../lib/passwordStrength';
import type { PasswordCardProps } from './password';

const props = defineProps<PasswordCardProps>();
const emit = defineEmits<{ changed: [] }>();

type Field = 'current' | 'password' | 'confirmation';

const current = ref('');
const password = ref('');
const confirmation = ref('');
const errors = ref<Partial<Record<Field, string[]>>>({});
const problem = ref('');
const done = ref(false);
const busy = ref(false);
// Somebody who was sent here by an expired password was on the way to somewhere else.
const sentHere = props.expired;

const strengthText = computed<string | null>(() => {
    const level = passwordStrength(password.value, props.minLength);
    if (level === null) return null;
    const words = {
        weak: props.copy.strengthWeak,
        fair: props.copy.strengthFair,
        strong: props.copy.strengthStrong,
    };
    return props.copy.strengthLabel.replace(':level', words[level]);
});

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}

/** The server names a policy rule (length, reuse, …), so whatever is not one of the other two fields is about the new password. */
function place(server: Record<string, string[]>): Partial<Record<Field, string[]>> {
    const placed: Partial<Record<Field, string[]>> = {};
    for (const [key, messages] of Object.entries(server)) {
        const field: Field =
            key === 'current_password'
                ? 'current'
                : key === 'password_confirmation'
                  ? 'confirmation'
                  : 'password';
        placed[field] = [...(placed[field] ?? []), ...messages];
    }
    return placed;
}

async function submit(): Promise<void> {
    if (busy.value) return;
    errors.value = {};
    problem.value = '';
    done.value = false;
    if (password.value !== confirmation.value) {
        errors.value = { confirmation: [props.copy.mismatch] };
        return;
    }

    busy.value = true;
    try {
        const response = await fetch('/api/staff/security/password', {
            method: 'PUT',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify({
                current_password: current.value,
                password: password.value,
                password_confirmation: confirmation.value,
            }),
        });
        if (response.ok) {
            current.value = password.value = confirmation.value = '';
            done.value = true;
            emit('changed');
            return;
        }
        const answer = (await response.json().catch(() => ({}))) as {
            detail?: string;
            errors?: Record<string, string[]>;
        };
        errors.value = place(answer.errors ?? {});
        if (Object.keys(errors.value).length === 0) {
            problem.value = answer.detail ?? props.copy.failed;
        }
    } catch {
        problem.value = props.copy.failed;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <section
        class="mt-10 rounded-lg border border-(--ds-border) bg-(--ds-panel-bg) p-6"
        aria-labelledby="password-card-title"
        data-testid="password-card"
    >
        <h2 id="password-card-title" class="text-lg font-semibold">{{ copy.title }}</h2>

        <p
            v-if="expired"
            role="status"
            data-testid="password-expired"
            class="mt-3 rounded border border-(--ds-warn-text) bg-(--ds-warn-bg) p-3 text-sm text-(--ds-warn-text)"
        >
            {{ copy.expiredNotice }}
        </p>

        <div role="status" data-testid="password-changed">
            <p
                v-if="done"
                class="mt-3 rounded border border-(--ds-success-text) bg-(--ds-success-bg) p-3 text-sm text-(--ds-success-text)"
            >
                {{ copy.done }}
                <a v-if="sentHere" href="/" class="font-semibold underline">{{ copy.continue }}</a>
            </p>
        </div>

        <form class="mt-4 max-w-md space-y-4" novalidate @submit.prevent="submit">
            <div>
                <PasswordField
                    v-model="current"
                    input-id="current-password"
                    :label="copy.currentLabel"
                    autocomplete="current-password"
                    :show-label="copy.showPassword"
                    :hide-label="copy.hidePassword"
                    described-by="current-password-error"
                />
                <div id="current-password-error" role="alert" data-testid="current-password-error">
                    <p
                        v-for="message in errors.current ?? []"
                        :key="message"
                        class="mt-1 text-sm text-(--ds-danger-text)"
                    >
                        {{ message }}
                    </p>
                </div>
            </div>

            <div>
                <PasswordField
                    v-model="password"
                    input-id="change-password"
                    :label="copy.passwordLabel"
                    autocomplete="new-password"
                    :show-label="copy.showPassword"
                    :hide-label="copy.hidePassword"
                    described-by="change-password-error change-password-needs"
                    meter-id="change-password-strength"
                    :meter-text="strengthText"
                />
                <div id="change-password-error" role="alert" data-testid="new-password-error">
                    <p
                        v-for="message in errors.password ?? []"
                        :key="message"
                        class="mt-1 text-sm text-(--ds-danger-text)"
                    >
                        {{ message }}
                    </p>
                </div>
                <div
                    id="change-password-needs"
                    data-testid="password-needs"
                    class="mt-2 text-xs text-(--ds-text-muted)"
                >
                    <p class="font-semibold">{{ copy.needsTitle }}</p>
                    <ul class="mt-1 list-disc space-y-0.5 ps-4">
                        <li v-for="rule in rules" :key="rule">{{ rule }}</li>
                    </ul>
                </div>
            </div>

            <div>
                <PasswordField
                    v-model="confirmation"
                    input-id="repeat-password"
                    :label="copy.confirmLabel"
                    autocomplete="new-password"
                    :show-label="copy.showPassword"
                    :hide-label="copy.hidePassword"
                    described-by="repeat-password-error"
                />
                <div id="repeat-password-error" role="alert" data-testid="repeat-password-error">
                    <p
                        v-for="message in errors.confirmation ?? []"
                        :key="message"
                        class="mt-1 text-sm text-(--ds-danger-text)"
                    >
                        {{ message }}
                    </p>
                </div>
            </div>

            <p v-if="problem" role="alert" class="text-sm text-(--ds-danger-text)">{{ problem }}</p>

            <button
                type="submit"
                :disabled="busy || current === '' || password === ''"
                :aria-busy="busy"
                data-testid="password-submit"
                class="min-h-11 rounded bg-(--ds-accent) px-4 py-2 text-sm font-medium text-(--ds-accent-contrast) disabled:opacity-50"
            >
                {{ copy.submit }}
            </button>
        </form>
    </section>
</template>
