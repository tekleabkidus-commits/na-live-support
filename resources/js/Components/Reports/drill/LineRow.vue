<script setup lang="ts">
// One line of the list behind a number, in the look of the inbox list (Doc 07 FR-09): number, customer and subject, status,
// time. A line the reader may not open stays, because the count would lie without it, and says no more than where it is.
import { computed } from 'vue';
import { formatInstant, formatValue } from '../format';
import type { Unit } from '../types';
import type { Say } from '../shell/words';
import type { Line, ListKind } from './list';

const props = defineProps<{
    line: Line;
    kind: ListKind;
    unit: Unit | null;
    timezone: string;
    withAgent: boolean;
    say: Say;
}>();

const CHANNELS: Record<string, string> = { telegram: '✈', webchat: '💬', fakechan: '💬', sms: '✉' };

const at = computed(() =>
    formatInstant(new Date(props.line.at_us / 1000).toISOString(), 'hour', props.timezone),
);
const channel = computed(() => {
    const key = props.line.chat?.channel ?? props.line.channel;
    return key === null ? '' : props.say('drill.channel.' + key);
});

const shut = computed(
    () =>
        props.line.hidden ||
        (props.kind === 'conversation' && props.line.chat === null && props.line.ticket === null),
);
const title = computed(() => {
    const { ticket, chat, sms, department } = props.line;
    if (shut.value) {
        const what = props.kind === 'conversation' ? 'drill.chat_hidden' : 'drill.hidden';
        if (department !== null) return props.say(what + '_in', { department });
        return props.say(what === 'drill.hidden' ? 'drill.hidden_nowhere' : what);
    }
    if (sms) return [sms.phone, sms.template].filter(Boolean).join(' — ');
    if (ticket) {
        return `${ticket.customer ?? props.say('drill.no_customer')} — ${ticket.subject ?? props.say('drill.no_subject')}`;
    }
    if (chat) return chat.customer ?? props.say('drill.no_customer');
    return (
        props.line.details.map((one) => `${one.label}: ${one.value}`).join(' · ') ||
        props.line.queue ||
        props.line.department ||
        channel.value ||
        at.value
    );
});
const href = computed(() => {
    if (shut.value) return null;
    if (props.line.ticket) return `/inbox/t/${props.line.ticket.id}`;
    return props.line.chat?.open ? `/inbox/c/${props.line.chat.id}` : null; // the inbox has no page for a chat without a ticket
});

/** The second line: where it was counted, and what else was true of it. */
const facts = computed(() => {
    const { line } = props;
    const out: string[] = [];
    if (props.unit !== null) out.push(formatValue(line.value, props.unit));
    if (shut.value) return [...out, props.say('drill.hidden_note')];
    if (line.ticket?.merged_into) {
        out.push(props.say('drill.merged_into', { number: line.ticket.merged_into }));
    }
    if (line.queue) out.push(line.queue);
    else if (line.department) out.push(line.department);
    if (line.sms?.gateway) out.push(line.sms.gateway);
    if (!line.ticket && channel.value && channel.value !== title.value) out.push(channel.value);
    if (line.ticket || line.chat || line.sms) {
        out.push(...line.details.map((one) => `${one.label}: ${one.value}`));
    }
    return out;
});

const state = computed(() => {
    if (shut.value) return null;
    const { sms, ticket } = props.line;
    if (sms) {
        const tone =
            sms.state === 'delivered'
                ? 'open'
                : ['undelivered', 'expired', 'failed'].includes(sms.state)
                  ? 'escalated'
                  : 'closed';
        return { text: props.say('drill.sms_state.' + sms.state) || sms.state, tone };
    }
    return ticket
        ? {
              text: props.say('drill.status.' + ticket.status) || ticket.status,
              tone: ticket.status.replaceAll('_', '-'),
          }
        : null;
});
</script>

<template>
    <li class="rp-line" :class="{ shut }" data-testid="list-line">
        <component
            :is="href ? 'a' : 'div'"
            :href="href ?? undefined"
            class="rp-line-a"
            :aria-label="
                href && line.ticket
                    ? `${say('drill.open_ticket', { number: line.ticket.number })}: ${title}`
                    : undefined
            "
        >
            <span v-if="line.ticket" class="rp-line-n">#{{ line.ticket.number }}</span>
            <span v-else-if="line.channel" class="rp-line-n" aria-hidden="true">{{
                CHANNELS[line.channel] ?? '▤'
            }}</span>
            <span class="rp-line-m">
                <span class="rp-line-t">{{ title }}</span>
                <span v-if="facts.length > 0 || (withAgent && line.agent)" class="rp-line-f">
                    <span v-if="withAgent && line.agent && !shut" class="rp-line-g">{{
                        line.agent
                    }}</span>
                    <span v-for="fact in facts" :key="fact">{{ fact }}</span>
                </span>
            </span>
            <span
                v-if="state"
                class="rp-line-s"
                :style="{
                    background: `var(--ds-status-${state.tone}-bg)`,
                    color: `var(--ds-status-${state.tone}-fg)`,
                }"
                >{{ state.text }}</span
            >
            <time class="rp-line-d" :datetime="new Date(line.at_us / 1000).toISOString()">{{
                at
            }}</time>
        </component>
    </li>
</template>

<style>
.rp-line {
    border-block-end: 1px solid var(--ds-border-soft);
}
.rp-line-a {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto auto;
    align-items: center;
    gap: 4px 10px;
    min-height: 44px;
    padding: 7px 16px;
    color: var(--ds-text-primary);
    text-decoration: none;
}
.rp-line-m {
    grid-column: 2;
}
a.rp-line-a:hover {
    background: var(--ds-row-hover);
}
a.rp-line-a:hover .rp-line-t {
    text-decoration: underline;
    text-underline-offset: 2px;
}
.rp-line-n,
.rp-line-d {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11.5px;
    color: var(--ds-text-muted);
    font-variant-numeric: tabular-nums;
}
.rp-line-d {
    grid-column: 4;
    text-align: end;
}
.rp-line-m,
.rp-line-t {
    display: block;
    min-width: 0;
}
.rp-line-t {
    font-size: 12.5px;
    overflow-wrap: anywhere;
    unicode-bidi: plaintext;
}
.rp-line-f {
    display: flex;
    flex-wrap: wrap;
    column-gap: 6px;
    color: var(--ds-text-muted);
    font-size: 11px;
}
.rp-line-f > span + span::before {
    content: '· ';
}
.rp-line-g {
    color: var(--ds-text-secondary);
    font-weight: 600;
}
.rp-line-s {
    grid-column: 3;
    padding: 1px 8px;
    border-radius: 999px;
    font-size: 10.5px;
    font-weight: 600;
    white-space: nowrap;
}
.rp-line.shut .rp-line-t {
    color: var(--ds-text-muted);
    font-style: italic;
}
@media (max-width: 639px) {
    .rp-line-a {
        grid-template-columns: minmax(0, 1fr) auto;
        padding: 9px 14px;
    }
    .rp-line-n {
        grid-column: 1;
        grid-row: 1;
    }
    .rp-line-s {
        grid-column: 2;
        grid-row: 1;
        justify-self: end;
    }
    .rp-line-m {
        grid-column: 1 / -1;
        grid-row: 2;
    }
    .rp-line-d {
        grid-column: 1 / -1;
        grid-row: 3;
        text-align: start;
    }
}
</style>
