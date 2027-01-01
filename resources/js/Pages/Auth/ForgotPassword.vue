<script setup lang="ts">
// Doc 02 FR-16 — request a reset link. The `sent` state is the UNIFORM answer
// (SEC-01/AC-01): it renders identically whether or not the address matched
// anything, because the server told us nothing either way.
import { ref } from 'vue';
import AuthCard from '../../Components/Auth/AuthCard.vue';

defineProps<{
    copy: {
        title: string;
        intro: string;
        emailLabel: string;
        submit: string;
        sent: string;
    };
}>();

const email = ref('');
const busy = ref(false);
const sent = ref(false);

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}

async function submit(): Promise<void> {
    busy.value = true;
    try {
        await fetch('/forgot-password', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify({ email: email.value }),
        });
        // The response body is deliberately uninformative; the sent state is
        // shown regardless (matching the server's own uniformity).
        sent.value = true;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AuthCard>
        <h1>{{ copy.title }}</h1>

        <p v-if="sent" class="door-note good" role="status">
            {{ copy.sent }}
        </p>

        <template v-else>
            <p class="door-lead">{{ copy.intro }}</p>

            <form class="door-form" @submit.prevent="submit">
                <div>
                    <label class="door-label" for="email">{{ copy.emailLabel }}</label>
                    <input
                        id="email"
                        v-model="email"
                        type="email"
                        autocomplete="email"
                        required
                        class="door-input"
                    />
                </div>

                <button type="submit" :disabled="busy" class="door-btn">
                    {{ copy.submit }}
                </button>
            </form>
        </template>
    </AuthCard>
</template>
