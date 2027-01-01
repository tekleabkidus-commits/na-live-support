<script setup lang="ts">
// "+ New ticket" (Doc 07 FR-03; Doc 06 FR-12: from a conversation, with its customer and channel
// filled in; frame B1-S04 "New ticket — blocked by an open one"). With a chat open, the ticket is about
// that chat; else the customer is looked up first, through the one scoped search.
//
// Fields a person may not set on a ticket are not here (absence); the server asks again.
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import DialogFrame from './DialogFrame.vue';
import PlacePicker, { type Place } from './PlacePicker.vue';
import { mintIdempotencyKey } from '../../lib/sendQueue';

const props = defineProps<{
    conversationId: string | null; // the open chat, if there is one
    can: Record<string, boolean | undefined>;
    t: Record<string, string>;
    priorities: Record<string, string>; // the words of the ticket panel
    xsrf: () => string;
}>();
const emit = defineEmits<{
    (e: 'close'): void;
    (e: 'open-ticket', ticketId: string, conversationId: string): void;
    (e: 'created', ticketId: string, conversationId: string, message: string): void;
}>();

type OpenTicket = {
    id: string | null;
    number: number | string | null;
    subject: string | null;
};
type Chat = {
    id: string;
    channel: string;
    last_customer_message_at: string | null;
    open_ticket: OpenTicket | null;
};
type Hits = {
    unavailable: boolean;
    customers: { id: string; display_name: string | null; username?: string | null }[];
    tickets: { id: string; number: number | string; conversation_id: string; subject?: string }[];
};

const say = (key: string, words: Record<string, string>): string => {
    let out = props.t[key] ?? '';
    for (const [name, word] of Object.entries(words)) out = out.replace(':' + name, () => word);
    return out;
};
async function read<T>(url: string): Promise<T | null> {
    const answer = await fetch(url, { headers: { Accept: 'application/json' } }).catch(() => null);
    return answer?.ok ? ((await answer.json().catch(() => null)) as T | null) : null;
}

// ── who: the chat, or a customer and one of their chats ────────────────────
const customer = ref('');
const chats = ref<Chat[] | null>(null);
const chatId = ref('');
const loading = ref(false);
const loadFailed = ref(false);
const chat = computed(() => chats.value?.find((one) => one.id === chatId.value) ?? null);
const blocked = computed(() => chat.value?.open_ticket ?? null);

let latest = 0;
async function loadChats(query: string): Promise<void> {
    const mine = ++latest;
    loading.value = true;
    loadFailed.value = false;
    const body = await read<{ customer: { name: string | null }; conversations: Chat[] }>(
        '/inbox/new-ticket/conversations?' + query,
    );
    if (mine !== latest) return;
    loading.value = false;
    loadFailed.value = body === null;
    if (body === null) return;
    customer.value = body.customer.name ?? '';
    chats.value = body.conversations;
    chatId.value = body.conversations.length === 1 ? (body.conversations[0]?.id ?? '') : '';
}
const byChat = (id: string): Promise<void> =>
    loadChats('conversation_id=' + encodeURIComponent(id));
const byCustomer = (id: string): Promise<void> =>
    loadChats('customer_id=' + encodeURIComponent(id));

const query = ref('');
const hits = ref<Hits | null>(null);
const searching = ref(false);
let searchTimer: ReturnType<typeof setTimeout> | null = null;
let latestSearch = 0;
watch(query, (value) => {
    if (searchTimer) clearTimeout(searchTimer);
    latestSearch += 1;
    hits.value = null;
    searching.value = value.trim().length >= 2;
    if (searching.value) searchTimer = setTimeout(() => void search(value.trim()), 250);
});
async function search(words: string): Promise<void> {
    const mine = ++latestSearch;
    const body = await read<Hits>('/inbox/search?q=' + encodeURIComponent(words));
    if (mine !== latestSearch) return;
    hits.value = body ?? { unavailable: true, customers: [], tickets: [] };
    searching.value = false;
}
const searchInput = ref<HTMLInputElement | null>(null);
function chooseAnother(): void {
    latest += 1;
    chats.value = null;
    chatId.value = '';
    loadFailed.value = false;
    void nextTick(() => searchInput.value?.focus());
}
const lastHeard = (one: Chat): string =>
    one.last_customer_message_at === null
        ? (props.t.never_wrote ?? '')
        : new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(
              new Date(one.last_customer_message_at),
          );

// ── what: the ticket ───────────────────────────────────────────────────────
const subject = ref('');
const priority = ref('normal');
const department = ref('');
const queue = ref('');
const tags = ref('');
const note = ref('');
const departments = ref<Place[]>([]);
const busy = ref(false);
const refusal = ref('');
// One chat is one ticket here: a second press, or one more try after no answer, is the same one.
const keys: Record<string, string> = {};

onMounted(async () => {
    if (props.conversationId !== null) void byChat(props.conversationId);
    const body = await read<{ departments: Place[] }>('/inbox/new-ticket/options');
    departments.value = body?.departments ?? [];
});

const tagList = computed(() => [
    ...new Set(
        tags.value
            .split(/[,፣]/) // the Amharic comma too
            .map((tag) => tag.trim())
            .filter((tag) => tag !== ''),
    ),
]);
const REFUSALS: Record<string, string> = {
    target_out_of_scope: 'place_gone',
    department_not_found: 'place_gone',
    queue_not_found: 'place_gone',
    field_not_permitted: 'field_refused',
};
async function create(): Promise<void> {
    if (busy.value || chat.value === null || blocked.value !== null) return;
    busy.value = true;
    refusal.value = '';
    try {
        const answer = await fetch('/inbox/new-ticket', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': props.xsrf(),
            },
            body: JSON.stringify({
                conversation_id: chat.value.id,
                key: (keys[chat.value.id] ??= mintIdempotencyKey()),
                subject: subject.value.trim() || null,
                priority: priority.value,
                department_id: department.value || null,
                queue_id: queue.value || null,
                tags: tagList.value,
                note: note.value.trim() || null,
            }),
        }).catch(() => null);
        const body = (await answer?.json().catch(() => null)) as {
            ticket_id?: string;
            conversation_id?: string;
            number?: number | string;
            visible?: boolean;
            code?: string;
            refusal_code?: string;
            open_ticket?: OpenTicket | null;
        } | null;
        if (answer?.ok && body?.ticket_id && body.conversation_id) {
            const number = String(body.number ?? '');
            if (body.visible === false) {
                emit('created', '', body.conversation_id, say('created_elsewhere', { number }));
            } else {
                emit('created', body.ticket_id, body.conversation_id, say('created', { number }));
            }
            return;
        }
        if (body?.code === 'open_ticket_exists' && body.open_ticket) {
            chat.value.open_ticket = body.open_ticket; // somebody was faster: the drawn card
            return;
        }
        refusal.value =
            props.t[
                answer === null
                    ? 'no_answer'
                    : (REFUSALS[body?.refusal_code ?? ''] ?? 'not_created')
            ] ?? '';
    } finally {
        busy.value = false;
    }
}
const title = computed(() =>
    customer.value === ''
        ? (props.t.new_title ?? '')
        : say('new_title_for', { name: customer.value }),
);
const field = {
    borderColor: 'var(--ds-border-strong)',
    background: 'var(--ds-panel-bg)',
    color: 'var(--ds-text-primary)',
};
</script>

<template>
    <DialogFrame
        name="new-ticket"
        :title="title"
        :close-label="t.cancel ?? ''"
        @close="emit('close')"
    >
        <p v-if="loading" role="status" class="text-xs" :style="{ color: 'var(--ds-text-muted)' }">
            {{ t.loading }}
        </p>

        <!-- Step 1: whose ticket. Only what this person's own search finds. -->
        <template v-else-if="chats === null">
            <p
                v-if="loadFailed"
                role="alert"
                data-testid="new-ticket-load-failed"
                class="mb-2 text-xs"
            >
                {{ t.load_failed }}
            </p>
            <label class="block text-[11px] font-semibold">
                {{ t.find }}
                <input
                    ref="searchInput"
                    v-model="query"
                    type="search"
                    maxlength="200"
                    autocomplete="off"
                    data-autofocus
                    data-testid="new-ticket-search"
                    class="mt-1 block min-h-11 w-full rounded-md border px-2 text-xs font-normal sm:min-h-9"
                    :style="field"
                    :placeholder="t.find_placeholder"
                />
            </label>
            <div aria-live="polite" class="mt-2 text-xs">
                <p v-if="searching" :style="{ color: 'var(--ds-text-muted)' }">{{ t.searching }}</p>
                <p v-else-if="hits?.unavailable" data-testid="new-ticket-search-down">
                    {{ t.search_down }}
                </p>
                <p
                    v-else-if="hits && hits.customers.length + hits.tickets.length === 0"
                    data-testid="new-ticket-nobody"
                >
                    {{ t.nobody }}
                </p>
                <p v-else-if="!hits" :style="{ color: 'var(--ds-text-muted)' }">
                    {{ t.from_conversation }}
                </p>
            </div>
            <ul v-if="hits" class="mt-1 flex flex-col">
                <li v-for="one in hits.customers" :key="one.id">
                    <button
                        type="button"
                        data-testid="new-ticket-customer"
                        class="flex min-h-11 w-full items-center gap-2 border-b px-1 text-start text-xs"
                        :style="{ borderColor: 'var(--ds-border-soft)' }"
                        @click="void byCustomer(one.id)"
                    >
                        <span class="font-semibold">{{ one.display_name }}</span>
                        <span v-if="one.username" :style="{ color: 'var(--ds-text-muted)' }"
                            >@{{ one.username }}</span
                        >
                    </button>
                </li>
                <li v-for="one in hits.tickets" :key="one.id">
                    <button
                        type="button"
                        data-testid="new-ticket-by-number"
                        class="flex min-h-11 w-full items-center gap-2 border-b px-1 text-start text-xs"
                        :style="{ borderColor: 'var(--ds-border-soft)' }"
                        @click="void byChat(one.conversation_id)"
                    >
                        <span class="font-semibold">#{{ one.number }}</span>
                        <span class="min-w-0 truncate">{{ one.subject }}</span>
                    </button>
                </li>
            </ul>
        </template>

        <template v-else>
            <p v-if="chats.length === 0" data-testid="new-ticket-no-chat" class="text-xs">
                {{ t.no_chat }}
            </p>

            <!-- Step 2: which conversation, when there is a choice. -->
            <fieldset v-else-if="chats.length > 1" data-testid="new-ticket-chats">
                <legend class="mb-1 text-[11px] font-semibold">{{ t.which_chat }}</legend>
                <label
                    v-for="one in chats"
                    :key="one.id"
                    class="flex min-h-11 items-center gap-2 text-xs sm:min-h-8"
                >
                    <input v-model="chatId" type="radio" name="new-ticket-chat" :value="one.id" />
                    <span class="font-semibold">{{ one.channel }}</span>
                    <span :style="{ color: 'var(--ds-text-muted)' }">{{ lastHeard(one) }}</span>
                    <span v-if="one.open_ticket" class="ms-auto">{{ t.has_open }}</span>
                </label>
            </fieldset>
            <p v-else-if="chat" data-testid="new-ticket-chat" class="text-xs">
                <span class="font-semibold">{{ chat.channel }}</span>
                · {{ lastHeard(chat) }}
            </p>
            <button
                type="button"
                data-testid="new-ticket-another"
                class="min-h-11 text-[11px] underline sm:min-h-8"
                :style="{ color: 'var(--ds-text-secondary)' }"
                @click="chooseAnother()"
            >
                {{ t.another_customer }}
            </button>

            <!-- B1-S04: blocked by the open one, with the way to it. -->
            <div
                v-if="blocked"
                role="status"
                data-testid="new-ticket-blocked"
                class="mt-2 rounded-lg border p-3 text-[11.5px]"
                :style="{
                    background: 'var(--ds-warn-bg)',
                    borderColor: 'var(--ds-warn-border)',
                    color: 'var(--ds-warn-text)',
                }"
            >
                <p class="text-xs font-semibold">{{ t.blocked_title }}</p>
                <p class="mt-1">
                    <template v-if="blocked.id">
                        #{{ blocked.number
                        }}<template v-if="blocked.subject"> · {{ blocked.subject }}</template
                        >.
                        {{ t.blocked_hint }}
                    </template>
                    <template v-else>{{ t.blocked_elsewhere }}</template>
                </p>
                <button
                    v-if="blocked.id && chat"
                    type="button"
                    data-testid="new-ticket-go"
                    class="mt-2 min-h-11 rounded-md px-3 text-[11.5px] font-semibold sm:min-h-8"
                    :style="{ background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' }"
                    @click="emit('open-ticket', blocked.id, chat.id)"
                >
                    {{ say('go_to', { number: String(blocked.number ?? '') }) }}
                </button>
            </div>

            <!-- Step 3: the ticket itself. -->
            <div v-else-if="chat" data-testid="new-ticket-form" class="mt-1 flex flex-col gap-3">
                <label class="block text-[11px] font-semibold">
                    {{ t.subject }}
                    <input
                        v-model="subject"
                        type="text"
                        maxlength="120"
                        data-autofocus
                        data-testid="new-ticket-subject"
                        class="mt-1 block min-h-11 w-full rounded-md border px-2 text-xs font-normal sm:min-h-9"
                        :style="field"
                    />
                    <span class="font-normal" :style="{ color: 'var(--ds-text-muted)' }">{{
                        t.subject_hint
                    }}</span>
                </label>
                <PlacePicker
                    v-if="departments.length > 0"
                    v-model:department="department"
                    v-model:queue="queue"
                    :departments="departments"
                    :no-department="t.place_routing"
                    :t="t"
                />
                <label v-if="can.tickets_priority_change" class="block text-[11px] font-semibold">
                    {{ priorities.priority_label }}
                    <select
                        v-model="priority"
                        data-testid="new-ticket-priority"
                        class="mt-1 block min-h-11 w-full rounded-md border px-2 text-xs font-normal sm:min-h-9"
                        :style="field"
                    >
                        <option
                            v-for="level in ['urgent', 'high', 'normal', 'low']"
                            :key="level"
                            :value="level"
                        >
                            {{ priorities['priority_' + level] }}
                        </option>
                    </select>
                </label>
                <label v-if="can.tickets_tags_manage" class="block text-[11px] font-semibold">
                    {{ t.tags }}
                    <input
                        v-model="tags"
                        type="text"
                        data-testid="new-ticket-tags"
                        class="mt-1 block min-h-11 w-full rounded-md border px-2 text-xs font-normal sm:min-h-9"
                        :style="field"
                    />
                </label>
                <label v-if="can.tickets_note" class="block text-[11px] font-semibold">
                    {{ t.first_note }}
                    <textarea
                        v-model="note"
                        rows="3"
                        maxlength="4000"
                        data-testid="new-ticket-note"
                        class="mt-1 block w-full resize-y rounded-md border px-2 py-1.5 text-xs font-normal"
                        :style="{
                            borderColor: 'var(--ds-border-strong)',
                            background: 'var(--ds-note-bg)',
                            color: 'var(--ds-note-fg)',
                        }"
                    ></textarea>
                    <span class="font-normal" :style="{ color: 'var(--ds-text-muted)' }">{{
                        t.first_note_hint
                    }}</span>
                </label>
            </div>
            <p
                v-if="refusal !== ''"
                role="alert"
                data-testid="new-ticket-refusal"
                class="mt-3 rounded-md border px-2 py-1.5 text-xs"
                :style="{
                    borderColor: 'var(--ds-danger-strong)',
                    color: 'var(--ds-danger-strong)',
                }"
            >
                {{ refusal }}
            </p>
        </template>

        <template #footer>
            <button
                type="button"
                data-testid="new-ticket-cancel"
                class="min-h-11 px-3 text-xs font-medium sm:min-h-9"
                :style="{ color: 'var(--ds-text-secondary)' }"
                @click="emit('close')"
            >
                {{ t.cancel }}
            </button>
            <button
                v-if="chat && !blocked"
                type="button"
                data-testid="new-ticket-create"
                class="min-h-11 rounded-md px-4 text-xs font-semibold disabled:opacity-50 max-sm:flex-1 sm:min-h-9"
                :style="{ background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' }"
                :disabled="busy"
                @click="void create()"
            >
                {{ t.create }}
            </button>
        </template>
    </DialogFrame>
</template>
