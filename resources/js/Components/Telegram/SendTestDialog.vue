<script setup lang="ts">
// FR-30: one test message to a chat the admin names, from the health page (a fixed sentence) or
// the messages page (the published wording; the server chooses the words, never this dialog).
import { ref } from 'vue';
import TelegramDialog from './TelegramDialog.vue';
import { fill } from './designer';
import { useTelegramAdmin } from './telegramAdmin';

const props = defineProps<{
    bot: { id: string; username: string };
    words: Record<string, string>;
    message?: { key: string; language: string; name: string; languageName: string };
}>();
const emit = defineEmits<{ done: [sent: boolean] }>();

const chat = ref('');
const { busy, problem, send } = useTelegramAdmin(() => props.words.failed ?? '');

async function go(): Promise<void> {
    const answer = await send('test', 'POST', `/admin/telegram/bots/${props.bot.id}/send-test`, {
        chat_id: chat.value.trim(),
        ...(props.message
            ? { template_key: props.message.key, language: props.message.language }
            : {}),
    });
    if (answer) emit('done', true);
}
</script>

<template>
    <TelegramDialog
        :title="words.test_title ?? ''"
        :cancel="words.cancel ?? ''"
        :confirm="(busy ? words.test_sending : words.test_send) ?? ''"
        action="send-test-confirm"
        :disabled="busy !== '' || chat.trim() === ''"
        :problem="problem"
        @confirm="go"
        @cancel="emit('done', false)"
    >
        <p class="mt-2 text-sm">
            {{
                fill(message ? words.test_template : words.test_plain, {
                    bot: bot.username,
                    name: message?.name ?? '',
                    language: message?.languageName ?? '',
                })
            }}
        </p>
        <label class="mt-3 block text-xs font-medium" for="tg-test-chat">{{
            words.test_chat
        }}</label>
        <input
            id="tg-test-chat"
            v-model="chat"
            inputmode="numeric"
            autocomplete="off"
            aria-describedby="tg-test-chat-help"
            class="mt-1 min-h-[44px] w-full rounded-lg border px-3 text-sm"
            :style="{
                borderColor: 'var(--ds-border-strong)',
                background: 'var(--ds-panel-bg)',
                color: 'var(--ds-text-primary)',
            }"
        />
        <p
            id="tg-test-chat-help"
            class="mt-1 text-xs"
            :style="{ color: 'var(--ds-text-secondary)' }"
        >
            {{ words.test_chat_help }}
        </p>
    </TelegramDialog>
</template>
