<script setup lang="ts">
// The paper-clip of the reply box (Doc 07 FR-18; B2-S01 attachment sheet, B3-S06 G08/G10): a menu on a
// wide screen, a sheet at the bottom on a phone, the same rows. Behind it stand ordinary file inputs, so a
// keyboard and a screen reader reach everything; drag and drop and paste are only shorter ways.
import { ref } from 'vue';
import { fileSize } from '../../../lib/fileSize';
import { useMenu } from '../../../lib/menu';

defineProps<{
    endings: string[];
    maxBytes: number | null;
    most: number;
    t: Record<string, string>;
}>();
const emit = defineEmits<{ (e: 'files', files: File[]): void }>();

const { open, opener, box, toggle, close, onKey } = useMenu();
const photos = ref<HTMLInputElement | null>(null);
const documents = ref<HTMLInputElement | null>(null);

function pick(input: HTMLInputElement | null): void {
    close();
    input?.click();
}
function picked(event: Event): void {
    const input = event.target as HTMLInputElement;
    const files = [...(input.files ?? [])];
    input.value = ''; // the same file can be chosen again
    if (files.length > 0) emit('files', files);
}
defineExpose({ focus: () => opener.value?.focus() });
</script>

<template>
    <div class="relative" @keydown="onKey">
        <button
            ref="opener"
            type="button"
            data-testid="attach-open"
            class="min-h-[32px] min-w-[32px] rounded text-sm max-sm:min-h-[44px] max-sm:min-w-[44px]"
            :style="{ color: 'var(--ds-text-secondary)' }"
            aria-haspopup="menu"
            :aria-expanded="open"
            :aria-label="t.attach"
            :title="t.attach"
            @click="toggle"
        >
            📎
        </button>
        <input
            ref="photos"
            data-testid="attach-photo-input"
            type="file"
            multiple
            hidden
            accept="image/*,video/*"
            @change="picked"
        />
        <input
            ref="documents"
            data-testid="attach-document-input"
            type="file"
            multiple
            hidden
            :accept="endings.join(',')"
            @change="picked"
        />
        <template v-if="open">
            <div class="fixed inset-0 z-30 max-sm:bg-black/50" @click="close()"></div>
            <div
                ref="box"
                role="menu"
                data-testid="attach-menu"
                :aria-label="t.attach"
                class="absolute bottom-full start-0 z-40 mb-1 w-64 rounded-md border p-1 text-xs max-sm:fixed max-sm:inset-x-0 max-sm:bottom-0 max-sm:mb-0 max-sm:w-full max-sm:rounded-b-none max-sm:p-3 max-sm:text-sm"
                :style="{
                    background: 'var(--ds-panel-bg)',
                    borderColor: 'var(--ds-border)',
                    color: 'var(--ds-text-primary)',
                }"
            >
                <button
                    type="button"
                    role="menuitem"
                    data-testid="attach-photo"
                    class="block min-h-[32px] w-full rounded px-2 text-start max-sm:min-h-[44px]"
                    @click="pick(photos)"
                >
                    <span aria-hidden="true">📷</span> {{ t.attach_photo }}
                </button>
                <button
                    type="button"
                    role="menuitem"
                    data-testid="attach-document"
                    class="block min-h-[32px] w-full rounded px-2 text-start max-sm:min-h-[44px]"
                    @click="pick(documents)"
                >
                    <span aria-hidden="true">📄</span> {{ t.attach_document }}
                </button>
                <p
                    v-if="maxBytes"
                    role="none"
                    class="px-2 py-1 text-[11px]"
                    :style="{ color: 'var(--ds-text-muted)' }"
                >
                    {{
                        (t.attach_limit ?? '')
                            .replace(':size', fileSize(maxBytes))
                            .replace(':most', String(most))
                    }}
                </p>
                <button
                    type="button"
                    role="menuitem"
                    class="hidden min-h-[44px] w-full rounded px-2 text-center max-sm:block"
                    @click="close()"
                >
                    {{ t.attach_cancel }}
                </button>
            </div>
        </template>
    </div>
</template>
