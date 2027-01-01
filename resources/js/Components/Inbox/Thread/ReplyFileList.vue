<script setup lang="ts">
// The files of the reply (Doc 07 FR-18, Doc 04 §9: progress with cancel for each; B1-DS media rows,
// B3-S06 G05–G07): name, size, how far it is, what is wrong with it in words, and a way to take it out.
import { nextTick, ref } from 'vue';
import {
    boxOf,
    mayTryAgain,
    previewOf,
    removeFile,
    tryAgain,
    type ReplyFile,
} from '../../../lib/replyFiles';
import { fileSize } from '../../../lib/fileSize';

const props = defineProps<{ conversationId: string; t: Record<string, string> }>();
const emit = defineEmits<{ (e: 'emptied'): void }>();

const list = ref<HTMLElement | null>(null);

const reason = (file: ReplyFile): string =>
    (props.t['file_' + file.why] ?? props.t.file_no_answer ?? '').replace(':size', () =>
        fileSize(boxOf(props.conversationId).maxBytes ?? 0),
    );
const named = (key: string, file: ReplyFile): string =>
    (props.t[key] ?? '').replace(':name', () => file.name);

/** The keyboard stays in the list: on the next file, or back in the box when none is left. */
async function takeOut(file: ReplyFile, index: number): Promise<void> {
    removeFile(props.conversationId, file);
    await nextTick();
    const buttons = list.value?.querySelectorAll<HTMLElement>('[data-role="file-remove"]');
    const next = buttons?.[Math.min(index, buttons.length - 1)];
    if (next) next.focus();
    else emit('emptied');
}
</script>

<template>
    <div v-if="boxOf(conversationId).files.length > 0" class="my-1">
        <ul
            ref="list"
            data-testid="reply-files"
            class="flex flex-col gap-1"
            :aria-label="t.files_label"
        >
            <li
                v-for="(file, index) in boxOf(conversationId).files"
                :key="file.key"
                data-role="reply-file"
                :data-state="file.state"
                class="flex items-center gap-2 rounded-md border px-2 py-1 text-xs"
                :style="{
                    borderColor:
                        file.state === 'failed'
                            ? 'var(--ds-danger-surface-border)'
                            : 'var(--ds-border)',
                    background:
                        file.state === 'failed' ? 'var(--ds-danger-bg)' : 'var(--ds-panel-soft)',
                    color: file.state === 'failed' ? 'var(--ds-danger-text)' : 'var(--ds-text-ink)',
                }"
            >
                <img
                    v-if="previewOf(conversationId, file)"
                    data-role="file-preview"
                    :src="previewOf(conversationId, file) ?? ''"
                    alt=""
                    class="h-9 w-9 shrink-0 rounded object-cover"
                />
                <span v-else aria-hidden="true">{{ file.kind === 'photo' ? '📷' : '📄' }}</span>
                <div class="min-w-0 flex-1">
                    <p class="truncate font-medium" :style="{ unicodeBidi: 'isolate' }">
                        {{ file.name }}
                    </p>
                    <p v-if="file.state === 'failed'" role="alert" data-role="file-error">
                        {{ reason(file) }}
                    </p>
                    <template v-else-if="file.state === 'ready'">{{
                        fileSize(file.bytes)
                    }}</template>
                    <template v-else>
                        <span>{{
                            file.progress === 100
                                ? t.file_checking
                                : (t.file_uploading ?? '').replace(
                                      ':percent',
                                      String(file.progress),
                                  )
                        }}</span>
                        <span
                            role="progressbar"
                            aria-valuemin="0"
                            aria-valuemax="100"
                            :aria-valuenow="file.progress"
                            :aria-label="named('file_progress', file)"
                            class="mt-0.5 block h-1 w-full overflow-hidden rounded"
                            :style="{ background: 'var(--ds-inset-bg)' }"
                        >
                            <span
                                class="block h-full"
                                :style="{
                                    width: file.progress + '%',
                                    background: 'var(--ds-accent)',
                                }"
                            ></span>
                        </span>
                    </template>
                </div>
                <button
                    v-if="mayTryAgain(file)"
                    type="button"
                    data-role="file-retry"
                    class="min-h-[32px] px-1 underline max-sm:min-h-[44px]"
                    :aria-label="named('file_retry_named', file)"
                    @click="tryAgain(conversationId, file)"
                >
                    {{ t.file_retry }}
                </button>
                <button
                    type="button"
                    data-role="file-remove"
                    class="min-h-[32px] min-w-[32px] rounded max-sm:min-h-[44px] max-sm:min-w-[44px]"
                    :aria-label="
                        named(
                            file.state === 'uploading' || file.state === 'waiting'
                                ? 'file_cancel'
                                : 'file_remove',
                            file,
                        )
                    "
                    @click="takeOut(file, index)"
                >
                    ✕
                </button>
            </li>
        </ul>
        <p
            v-if="boxOf(conversationId).files.length > 1"
            class="mt-1 text-[10px]"
            :style="{ color: 'var(--ds-text-muted)' }"
        >
            {{ t.files_each }}
        </p>
    </div>
</template>
