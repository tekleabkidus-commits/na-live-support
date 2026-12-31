<script setup lang="ts">
// Doc 16 FR-01, SEC-06 (B7-S11 K02 to K05): one picture of the look. It is refused here, at the upload,
// with the number that was wrong, and what the check took out of it is said and not hidden.
import { computed, ref } from 'vue';
import { choice, text, type Texts } from '../Settings/screens';
import { pixelsOf } from './pixels';
import type { Picture } from './types';

const props = defineProps<{
    kind: 'logo_light' | 'logo_dark' | 'favicon' | 'login_background';
    label: string;
    help?: string;
    picture: Picture | null;
    accept: string;
    locked: boolean;
    copy: Texts;
    shell: Texts;
    problem?: string;
}>();
const emit = defineEmits<{ taken: [Picture | null] }>();
const i = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'identity.' + key, vars);

const field = ref<HTMLInputElement | null>(null);
const busy = ref(false);
const refused = ref('');
const said = ref('');
const facts = computed(() => {
    const p = props.picture;
    if (!p) return '';
    const size = choice('{0} |[1,*] ' + Math.max(1, Math.ceil(p.size / 1024)) + ' KB', p.size);
    return [p.name, size, p.width && p.height ? `${p.width} × ${p.height}` : '']
        .filter(Boolean)
        .join(' · ');
});

async function send(e: Event): Promise<void> {
    const file = (e.target as HTMLInputElement).files?.[0];
    if (!file) return;
    busy.value = true;
    refused.value = said.value = '';
    const headers = {
        Accept: 'application/json',
        'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? ''),
    };
    try {
        const body = new FormData();
        body.append('file', file);
        const base = '/admin/settings/branding/pictures/';
        const r = await fetch(base + props.kind, { method: 'POST', headers, body });
        const json = (await r.json().catch(() => ({}))) as { asset?: Picture; detail?: string };
        if (!r.ok || !json.asset) {
            refused.value = json.detail ?? text(props.shell, 'failed');
            return;
        }
        if (json.asset.stripped.length)
            said.value = i('cleaned', { what: json.asset.stripped.join(', ') });
        if (json.asset.mime === 'image/svg+xml') {
            // Mail programs cannot show a drawing: this browser makes the pixels for them, from the
            // cleaned file and not from the one that was sent.
            const pixels = await pixelsOf(json.asset.url);
            const taken =
                pixels === null ? false : await give(base, json.asset.id, pixels, headers);
            if (!taken) said.value = [said.value, i('no_pixels')].filter(Boolean).join(' ');
        }
        emit('taken', json.asset);
    } catch {
        refused.value = text(props.shell, 'offline');
    } finally {
        busy.value = false;
        if (field.value) field.value.value = '';
    }
}
async function give(
    base: string,
    id: string,
    pixels: Blob,
    headers: Record<string, string>,
): Promise<boolean> {
    const body = new FormData();
    body.append('file', pixels, 'logo.png');
    const r = await fetch(`${base}${id}/pixels`, { method: 'POST', headers, body });
    return r.ok && ((await r.json()) as { taken: boolean }).taken;
}
</script>

<template>
    <div class="br-f" :data-testid="'picture-' + kind">
        <span class="br-label">{{ label }}</span>
        <p v-if="help" class="set-muted">{{ help }}</p>
        <div
            class="br-slot"
            :class="{ night: kind === 'logo_dark', wide: kind === 'login_background' }"
        >
            <img v-if="picture" :src="picture.url" :alt="picture.name" />
            <span v-else>{{ i('none') }}</span>
        </div>
        <div class="br-row">
            <span class="set-muted" data-testid="picture-facts">{{
                busy ? i('uploading') : facts
            }}</span>
            <template v-if="!locked">
                <button
                    type="button"
                    class="set-btn sm"
                    :disabled="busy"
                    :aria-label="(picture ? i('replace') : i('upload')) + ': ' + label"
                    @click="field?.click()"
                >
                    {{ picture ? i('replace') : i('upload') }}
                </button>
                <button
                    v-if="picture"
                    type="button"
                    class="set-link"
                    :aria-label="i('remove') + ': ' + label"
                    @click="emit('taken', null)"
                >
                    {{ i('remove') }}
                </button>
                <input
                    ref="field"
                    type="file"
                    hidden
                    :accept="accept"
                    :data-testid="'file-' + kind"
                    @change="send"
                />
            </template>
        </div>
        <p v-if="refused || problem" class="set-bad" role="alert">{{ refused || problem }}</p>
        <p v-if="said" class="set-good" role="status">{{ said }}</p>
        <p v-if="picture?.warning" class="br-warn" role="note">{{ picture.warning }}</p>
        <slot />
    </div>
</template>
