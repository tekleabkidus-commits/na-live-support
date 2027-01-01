<script setup lang="ts">
// Doc 02 FR-16's dedicated dead-link screen — one screen for every kind of
// dead (SEC-01; the server never said which kind). For a reset link the way
// forward is the forgot-password page; for an invitation it is EC-04's
// self-service resend, which posts from right here and shows the same uniform
// answer as every other request path.
import { ref } from 'vue';
import AuthCard from '../../Components/Auth/AuthCard.vue';

const props = defineProps<{
    purpose: string;
    requestAgainUrl?: string;
    resendUrl?: string;
    copy: {
        title: string;
        body: string;
        requestAgain: string;
        emailLabel?: string;
        resent?: string;
    };
}>();

const email = ref('');
const busy = ref(false);
const sent = ref(false);

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}

async function resend(): Promise<void> {
    if (!props.resendUrl) {
        return;
    }
    busy.value = true;
    try {
        await fetch(props.resendUrl, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify({ email: email.value }),
        });
        sent.value = true;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AuthCard>
        <h1>{{ copy.title }}</h1>
        <p class="door-lead">{{ copy.body }}</p>

        <a v-if="requestAgainUrl" :href="requestAgainUrl" class="door-btn mt-6">
            {{ copy.requestAgain }}
        </a>

        <template v-if="resendUrl">
            <p v-if="sent" class="door-note good" role="status">
                {{ copy.resent }}
            </p>

            <form v-else class="door-form" @submit.prevent="resend">
                <div>
                    <label class="door-label" for="resend-email">{{ copy.emailLabel }}</label>
                    <input
                        id="resend-email"
                        v-model="email"
                        type="email"
                        autocomplete="email"
                        required
                        class="door-input"
                    />
                </div>

                <button type="submit" :disabled="busy" class="door-btn">
                    {{ copy.requestAgain }}
                </button>
            </form>
        </template>
    </AuthCard>
</template>
