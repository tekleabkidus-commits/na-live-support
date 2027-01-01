<script setup lang="ts">
// FR-14 — one message, the full Doc 04 §8/§9 contract: in/out bubbles,
// note style (structurally distinct — N-04's visual arm), tombstones
// (presence, never content), media (photo opens the B12-S01 lightbox),
// delivery states with DOC 05 AC-07's LAW: the UI NEVER renders a
// delivered state for Telegram — a 'delivered' payload draws the SENT
// glyph on a telegram thread (sabotage #7 gives delivered its own glyph
// and the DOM assertion goes red). B12-S02: the edited marker with
// history-by-capability. EC-10: 40-line clamp with "show more".
// US-03 (Doc 05 closing row): owner-phone attribution renders MARKED.
import { computed, ref } from 'vue';
import { fileStateText } from '../../../lib/fileState';
import { fileSize } from '../../../lib/fileSize';
import type { Revision } from '../../../lib/sentMessage';
import MessageActions from './MessageActions.vue';

type Media = {
    url?: string;
    duration_seconds?: number | null;
    kind?: string;
    alt_text?: string | null;
    scan_status?: string;
    name?: string | null;
    bytes?: number | null;
    transcript_ref?: { text?: string } | null;
    ocr_ref?: {
        receipt?: boolean;
        fields?: Record<string, { value: string; confidence: number }>;
    } | null;
};

const props = defineProps<{
    message: Record<string, unknown>;
    channel: string;
    t: Record<string, string>;
    canReply?: boolean;
}>();

const emit = defineEmits<{
    (e: 'open-media', media: Media): void;
    (e: 'open-history', id: string): void;
    (e: 'jump-to', id: string): void;
    (e: 'retry', id: string): void;
    (e: 'revise', id: string, kind: 'edit' | 'delete'): void;
}>();

const str = (key: string): string => {
    const value = props.message[key];
    return typeof value === 'string' ? value : '';
};

const isOut = computed(() => str('direction') === 'out');
const isNote = computed(() => props.message.is_internal === true);
const isDeleted = computed(() => str('deleted_at') !== '');

const meta = computed(() => (props.message.channel_meta ?? {}) as Record<string, unknown>);

// S09 step 12 (the COUNTERSIGNED Doc 07 slot-fill packet) — Doc 09 FR-19c /
// AC-05: an AI-authored message carries the AI accent AND a text label (never
// colour alone); FR-15: a translated agent message carries the original on
// hover/title — ABSENT when channel_meta has no ai_translation.
const isAi = computed(() => str('author_type') === 'ai');
const showOriginal = ref(false);
const aiTranslation = computed(() => {
    const raw = meta.value.ai_translation;
    if (typeof raw !== 'object' || raw === null) return null;
    const record = raw as Record<string, unknown>;
    return typeof record.original_text === 'string'
        ? {
              original: record.original_text,
              source: typeof record.source_language === 'string' ? record.source_language : '',
          }
        : null;
});
const ownerPhone = computed(() => meta.value.reported_agent_type === 'owner_phone');

// ── AC-07 (Doc 05, the closing proof): the truthful-receipts glyph map.
// 'delivered' COLLAPSES INTO 'sent' for telegram — there is no delivered
// glyph in this DOM, across ALL message states. Sabotage #7's target.
const deliveryGlyph = computed((): { glyph: string; state: string; label: string } | null => {
    const state = str('delivery_state');
    if (!isOut.value || state === '') {
        return null;
    }
    const truthful = props.channel === 'telegram' && state === 'delivered' ? 'sent' : state;
    const map: Record<string, { glyph: string; label: string }> = {
        queued: { glyph: '◷', label: props.t.state_queued ?? '' },
        sending: { glyph: '…', label: props.t.state_sending ?? '' },
        sent: { glyph: '✓', label: props.t.state_sent ?? '' },
        delivered: { glyph: '✓✓', label: props.t.state_sent ?? '' },
        failed_retryable: { glyph: '⚠', label: props.t.state_retrying ?? '' },
        failed_final: { glyph: '⚠', label: props.t.state_failed ?? '' },
        canceled: { glyph: '⊘', label: props.t.state_canceled ?? '' },
    };
    const entry = map[truthful] ?? null;

    return entry === null ? null : { glyph: entry.glyph, state: truthful, label: entry.label };
});

// Doc 04 FR-13: a failed(final) reply can go back into the queue. When the channel
// could not confirm the first send, the agent is told so BEFORE the button (ADR 0025).
const failed = computed(() => isOut.value && str('delivery_state') === 'failed_final');
const canRetry = computed(() => failed.value && props.canReply === true);
const deliveryUnknown = computed(() => failed.value && str('failed_reason') === 'delivery_unknown');

// EC-10: clamp at 40 lines; "show more" expands.
const expanded = ref(false);
const lines = computed(() => str('body').split('\n'));
const clamped = computed(() => lines.value.length > 40 && !expanded.value);
const visibleBody = computed(() =>
    clamped.value ? lines.value.slice(0, 40).join('\n') : str('body'),
);

const mediaItems = computed(() =>
    Array.isArray(props.message.media) ? (props.message.media as Media[]) : [],
);
// Doc 04 EC-02 / EC-11: a file that is not here says why, in words. It is on its way (first fetch, or on hold until
// the scan can be done), or it came to an end without being brought in. Never the file, never a code.
const onItsWay = (item: Media): boolean =>
    item.scan_status === 'pending' || item.scan_status === 'scanning';
const fileNote = (item: Media): string =>
    ['clean', 'infected'].includes(item.scan_status ?? 'clean')
        ? ''
        : fileStateText(props.t, item.scan_status ?? '');
// How long a voice note is, before it is opened (B1-DS: "0:12").
const playTime = (seconds: number): string =>
    Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
// P-F1-BUBBLE clause 2 (countersigned) — Doc 04 EC-07 / Doc 09 FS-03: a voice message whose
// transcript is absent (no transcript text, no transcript_ref on the voice media) carries a
// labelled degrade line; the audio itself is Doc 04's media and plays as normal.
const transcriptUnavailable = computed(() => {
    const voice = str('kind') === 'voice' || mediaItems.value.some((m) => m.kind === 'voice');
    if (mediaItems.value.some((m) => m.kind === 'voice' && fileNote(m) !== '')) return false; // no audio to play
    if (!voice || str('transcript') !== '') return false;
    return !mediaItems.value.some((m) => m.kind === 'voice' && !!m.transcript_ref?.text);
});
// Doc 09 EC-03 / FR-19c (ADR 0088): the fields a machine read on a receipt, in one order, for the agent's own check.
const CLEAR_FROM = 0.6;
function receiptLine(item: Media): string {
    const fields = item.ocr_ref?.fields ?? {};
    return ['amount', 'currency', 'reference', 'timestamp', 'method']
        .map((name) => fields[name])
        .filter((field) => field !== undefined)
        .map((field) =>
            field.confidence < CLEAR_FROM
                ? `${field.value} (${props.t.receipt_unclear ?? ''})`
                : field.value,
        )
        .join(' · ');
}

const clock = (key: string): string => {
    const stamp = str(key);
    return stamp
        ? new Date(stamp).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
        : '';
};
const time = computed(() => clock('created_at'));

// A file that was sent with its name shows it, with its size (Doc 04 §9).
const fileLabel = (item: Media, kind: string): string =>
    item.name ? item.name + (item.bytes ? ' · ' + fileSize(item.bytes) : '') : kind;
const opens = (words: string | undefined, item: Media): string =>
    item.name ? `${words ?? ''}: ${item.name}` : (words ?? '');

// B12-S02: what can be done with a sent reply, how many versions there are (only for a person who may open
// them), and who took a deleted one back.
const rule = computed(() => (props.message.revision as Revision | null | undefined) ?? null);
const versions = computed(() => Number(props.message.versions ?? 0));
const tombstone = computed(() => {
    if (props.message.deleted_by === 'staff') {
        const name = str('deleted_by_name');
        return name === ''
            ? props.t.deleted_by_staff
            : (props.t.deleted_by_name ?? '').replace(':name', () => name);
    }
    return props.message.deleted_by === 'customer' ? props.t.deleted_by_customer : props.t.deleted;
});
</script>

<template>
    <div
        :data-message="message.id"
        :data-kind="str('kind')"
        class="flex"
        :class="isOut ? 'justify-end' : 'justify-start'"
    >
        <div
            class="max-w-[75%] rounded-lg px-3 py-2"
            :style="
                isNote
                    ? {
                          background: 'var(--ds-note-bg)',
                          color: 'var(--ds-note-fg)',
                          border: '1px dashed var(--ds-border-strong)',
                      }
                    : isAi
                      ? {
                            // P-F1-BUBBLE clause 1 (countersigned): the B1-DS AI anatomy —
                            // ai-bg, a 1 px ai-border, a 3 px ai-edge inline-start edge, body in
                            // text-primary; the ✦ marker keeps ai-fg on its own style.
                            background: 'var(--ds-ai-bg)',
                            color: 'var(--ds-text-primary)',
                            border: '1px solid var(--ds-ai-border)',
                            borderInlineStart: '3px solid var(--ds-ai-edge)',
                        }
                      : isOut
                        ? { background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' }
                        : { background: 'var(--ds-panel-soft)', color: 'var(--ds-text-primary)' }
            "
        >
            <!-- Note banner (N-04's visual arm). -->
            <p
                v-if="isNote"
                class="mb-1 text-[10px] font-bold uppercase tracking-wide"
                data-role="note-banner"
            >
                🔒 {{ t.internal_note }}
            </p>
            <!-- Doc 09 FR-19c: the AI marker — accent + TEXT, on every AI-authored message. -->
            <p
                v-if="isAi"
                class="mb-1 text-[10px] font-bold uppercase tracking-wide"
                data-role="ai-marker"
                :style="{ color: 'var(--ds-ai-fg)' }"
            >
                ✦ {{ t.ai_author }}
            </p>
            <!-- Doc 09 FR-15: the translation marker — the agent's original on hover/title; absent without ai_translation. -->
            <div
                v-if="aiTranslation"
                class="mb-1 text-[10px]"
                data-role="ai-translation"
                :title="(t.translated_from ?? '').replace(':original', aiTranslation.original)"
                :style="{ color: 'var(--ds-ai-fg)' }"
            >
                ✦ {{ t.translated }}
                <button type="button" class="ms-1 underline" @click="showOriginal = !showOriginal">
                    {{ t.translated_show_original }}
                </button>
                <span
                    v-if="showOriginal"
                    data-role="ai-translation-original"
                    class="block"
                    :style="{ color: 'var(--ds-text-primary)' }"
                    >{{ aiTranslation.original }}</span
                >
            </div>

            <!-- US-03: owner-phone attribution, marked. -->
            <p
                v-if="ownerPhone"
                data-role="owner-phone-chip"
                class="mb-1 text-[10px] font-semibold"
            >
                📱 {{ t.owner_phone
                }}<template v-if="meta.owner_phone_display">
                    · {{ meta.owner_phone_display }}</template
                >
            </p>

            <!-- Reply reference (Doc 04 EC-08: click jumps, fetching context). -->
            <button
                v-if="str('reply_to_message_id')"
                type="button"
                data-role="reply-ref"
                class="mb-1 block w-full truncate rounded border-s-2 px-1.5 py-0.5 text-start text-[10px]"
                :style="{ borderColor: 'var(--ds-border-strong)' }"
                @click="emit('jump-to', str('reply_to_message_id'))"
            >
                {{ t.reply_ref }}
            </button>

            <!-- Tombstone: presence, never content. -->
            <p v-if="isDeleted" data-role="tombstone" class="text-xs italic">
                {{ tombstone }}
            </p>

            <template v-else>
                <!-- Media -->
                <div v-for="(item, index) in mediaItems" :key="index" class="mb-1">
                    <button
                        v-if="item.kind === 'photo' && item.scan_status === 'clean'"
                        type="button"
                        data-role="media-photo"
                        class="rounded border px-2 py-1 text-xs underline"
                        :style="{ borderColor: 'var(--ds-border-soft)' }"
                        :aria-label="opens(t.open_photo, item)"
                        @click="emit('open-media', item)"
                    >
                        📷 {{ fileLabel(item, t.photo ?? '') }}
                    </button>
                    <!-- Any other CLEAN kind (file, voice, video) opens through
                         the same staff door; the server gives a url only to a
                         clean stored item (SEC-04 as an absence). -->
                    <button
                        v-else-if="item.scan_status === 'clean' && item.url"
                        type="button"
                        data-role="media-attachment"
                        :data-kind="item.kind"
                        class="rounded border px-2 py-1 text-xs underline"
                        :style="{ borderColor: 'var(--ds-border-soft)' }"
                        :aria-label="opens(t.open_attachment, item)"
                        @click="emit('open-media', item)"
                    >
                        📎
                        {{ fileLabel(item, t['kind_' + item.kind] ?? t.attachment ?? '') }}
                        <template v-if="item.duration_seconds">{{
                            '· ' + playTime(item.duration_seconds)
                        }}</template>
                    </button>
                    <button
                        v-else-if="item.scan_status === 'infected'"
                        type="button"
                        data-role="media-infected"
                        class="rounded border px-2 py-1 text-xs"
                        :style="{ borderColor: 'var(--ds-danger-border)' }"
                        @click="emit('open-media', item)"
                    >
                        ⛔ {{ t.media_infected }}
                    </button>
                    <span
                        v-else-if="fileNote(item) !== ''"
                        :data-role="onItsWay(item) ? 'media-pending' : 'media-ended'"
                        :data-state="item.scan_status"
                        class="text-xs"
                    >
                        <template v-if="!onItsWay(item)">⚠ </template>{{ fileNote(item) }}
                    </span>
                    <p
                        v-if="item.transcript_ref?.text || receiptLine(item)"
                        :data-role="item.transcript_ref?.text ? 'transcript' : 'receipt-reading'"
                        class="mt-1 whitespace-pre-wrap break-words text-xs"
                    >
                        <span class="block font-semibold" :style="{ color: 'var(--ds-ai-fg)' }"
                            >✦
                            {{
                                item.transcript_ref?.text ? t.transcript_by_ai : t.receipt_by_ai
                            }}</span
                        >
                        {{ item.transcript_ref?.text ?? receiptLine(item) }}
                    </p>
                </div>

                <p
                    v-if="transcriptUnavailable"
                    data-role="transcript-unavailable"
                    class="mb-1 text-xs"
                    :style="{ color: 'var(--ds-text-muted)' }"
                >
                    {{ t.transcript_unavailable }}
                </p>

                <!-- Body with EC-10's clamp. -->
                <p
                    v-if="visibleBody"
                    data-role="body"
                    class="whitespace-pre-wrap break-words text-sm"
                >
                    {{ visibleBody }}
                </p>
                <button
                    v-if="lines.length > 40"
                    type="button"
                    data-role="clamp-toggle"
                    class="mt-1 text-xs underline"
                    @click="expanded = !expanded"
                >
                    {{ expanded ? t.show_less : t.show_more }}
                </button>
            </template>

            <p v-if="deliveryUnknown" data-role="delivery-unknown" class="mt-1 text-xs">
                {{ t.delivery_unknown }}
            </p>

            <p
                v-if="isOut && message.set_aside === true"
                data-role="set-aside"
                class="mt-1 text-xs"
            >
                {{ t.set_aside }}
            </p>

            <!-- Meta line: time, edited marker (B12-S02), delivery glyph. -->
            <p class="mt-1 flex items-center gap-1.5 text-[10px]">
                <span>{{ time }}</span>
                <span v-if="isDeleted" data-role="deleted-time">
                    {{ (t.deleted_time ?? '').replace(':time', clock('deleted_at')) }}
                </span>
                <!-- The word is always there; it opens something only for a person who may read it. -->
                <button
                    v-else-if="str('edited_at') && versions > 0"
                    type="button"
                    data-role="edited-marker"
                    class="underline decoration-dotted max-sm:min-h-[44px]"
                    @click="emit('open-history', String(message.id))"
                >
                    {{ (t.edited_versions ?? '').replace(':count', String(versions)) }}
                </button>
                <span v-else-if="str('edited_at')" data-role="edited-marker">{{ t.edited }}</span>
                <span
                    v-if="deliveryGlyph"
                    :data-delivery-glyph="deliveryGlyph.state"
                    role="img"
                    :aria-label="deliveryGlyph.label"
                    >{{ deliveryGlyph.glyph }} {{ deliveryGlyph.label }}</span
                >
                <button
                    v-if="canRetry"
                    type="button"
                    data-role="retry"
                    class="underline"
                    @click="emit('retry', String(message.id))"
                >
                    {{ t.retry }}
                </button>
                <MessageActions
                    v-if="rule && !isDeleted"
                    class="ms-auto"
                    :rule="rule"
                    :text="str('body')"
                    :t="t"
                    @revise="(kind) => emit('revise', String(message.id), kind)"
                />
            </p>
        </div>
    </div>
</template>
