<script setup lang="ts">
// The frozen B7-S07 G04, for what a gateway's vendor is given: shown once, copied, and closed only after "I have stored it".
import { onMounted, ref } from 'vue';

defineProps<{
    t: Record<string, string>;
    title: string;
    values: { key: string; label: string; value: string }[];
}>();
const emit = defineEmits<{ done: [] }>();
const box = ref<HTMLElement | null>(null);
const stored = ref(false);
const copied = ref<Record<string, 'copied' | 'copy_failed'>>({});

async function copy(key: string, value: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(value);
        copied.value[key] = 'copied';
    } catch {
        copied.value[key] = 'copy_failed';
    }
}
onMounted(() => box.value?.focus());
</script>

<template>
    <section
        ref="box"
        class="sms-card sms-page sms-once"
        tabindex="-1"
        :aria-label="title"
        data-testid="gateway-once"
    >
        <h3>{{ title }}</h3>
        <p class="bo-warnbox">
            <b>{{ t.once }}</b> {{ t.once_note }}
        </p>
        <div v-for="v in values" :key="v.key" class="sms-field">
            <span>{{ v.label }}</span>
            <code class="sms-code" dir="ltr" :data-testid="`gateway-once-${v.key}`">{{
                v.value
            }}</code>
            <span class="sms-row">
                <button
                    type="button"
                    class="sms-btn"
                    :aria-label="`${t.copy}: ${v.label}`"
                    @click="copy(v.key, v.value)"
                >
                    {{ t.copy }}
                </button>
                <span role="status" class="sms-muted">{{ t[copied[v.key] ?? ''] }}</span>
            </span>
        </div>
        <label class="sms-row">
            <input v-model="stored" type="checkbox" data-testid="gateway-once-stored" />
            {{ t.once_stored }}
        </label>
        <div>
            <button
                type="button"
                class="sms-btn sms-btn-primary"
                :disabled="!stored"
                data-testid="gateway-once-done"
                @click="emit('done')"
            >
                {{ t.once_done }}
            </button>
        </div>
    </section>
</template>
