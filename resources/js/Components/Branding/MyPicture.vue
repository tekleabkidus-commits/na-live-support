<script setup lang="ts">
// R-D10-2: a person's own picture, on their own page. It is asked for when the page opens, because
// this page is drawn before a company is known.
import { onMounted, ref } from 'vue';
import { ask, text, type Texts } from '../Settings/screens';

const props = defineProps<{ copy: Texts }>();
const t = (path: string): string => text(props.copy, path);
const src = ref<string | null>(null);
const shown = ref(false);
const busy = ref(false);
const problem = ref('');
const picker = ref<HTMLInputElement | null>(null);
const DOOR = '/admin/settings/picture';

onMounted(async () => {
    const r = await ask(props.copy, 'GET', DOOR);
    if (!r.ok) return; // somebody without a workspace has nobody to show a picture to
    src.value = (r.json.picture as string | null) ?? null;
    shown.value = true;
});
async function give(e: Event): Promise<void> {
    const file = (e.target as HTMLInputElement).files?.[0];
    if (!file) return;
    busy.value = true;
    problem.value = '';
    const body = new FormData();
    body.append('file', file);
    try {
        const r = await fetch(DOOR, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(
                    document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '',
                ),
            },
            body,
        });
        const json = (await r.json()) as Record<string, unknown>;
        if (r.ok) src.value = String(json.picture);
        else problem.value = String(json.detail ?? t('failed'));
    } catch {
        problem.value = t('offline');
    } finally {
        busy.value = false;
        if (picker.value) picker.value.value = '';
    }
}
async function remove(): Promise<void> {
    busy.value = true;
    const r = await ask(props.copy, 'DELETE', DOOR);
    busy.value = false;
    problem.value = r.problem;
    if (r.ok) src.value = null;
}
</script>

<template>
    <section
        v-if="shown"
        class="mt-6 flex flex-wrap items-center gap-4 rounded-lg border border-(--ds-border) bg-(--ds-panel-bg) p-4"
        data-testid="my-picture"
    >
        <span
            class="inline-flex size-16 flex-none items-center justify-center overflow-hidden rounded-full bg-(--ds-row-hover) text-(--ds-text-muted)"
        >
            <img v-if="src" :src="src" :alt="t('alt')" class="size-full object-cover" />
            <span v-else aria-hidden="true">☺</span>
        </span>
        <div class="min-w-0 flex-1">
            <h2 class="text-base font-semibold">{{ t('title') }}</h2>
            <p class="text-sm text-(--ds-text-muted)">{{ t('body') }}</p>
            <p v-if="problem" role="alert" class="mt-1 text-sm text-(--ds-danger-text)">
                {{ problem }}
            </p>
        </div>
        <input
            ref="picker"
            type="file"
            accept="image/png,image/jpeg,image/webp"
            class="sr-only"
            tabindex="-1"
            :aria-label="t('choose')"
            data-testid="my-picture-file"
            @change="give"
        />
        <button
            type="button"
            class="min-h-11 rounded border border-(--ds-border-strong) px-4 py-2 text-sm"
            :disabled="busy"
            @click="picker?.click()"
        >
            {{ t(src ? 'change' : 'choose') }}
        </button>
        <button
            v-if="src"
            type="button"
            class="min-h-11 rounded border border-(--ds-border-strong) px-4 py-2 text-sm"
            :disabled="busy"
            data-testid="my-picture-remove"
            @click="remove"
        >
            {{ t('remove') }}
        </button>
    </section>
</template>
