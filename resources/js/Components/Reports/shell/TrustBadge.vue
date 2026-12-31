<script setup lang="ts">
// E04/E05: how much to trust the numbers behind this door. A badge that is always green teaches people to ignore it, so
// each state has its own colour, sign and words, and a button that says what it means. No engineering words here.
// `wide` = the full words of the home page; without it the short chip of a report page, and on a phone the wide one is a
// block under the title, open where it warns.
import { computed, ref } from 'vue';
import { moment, type Health } from './health';
import { useDialog } from './useDialog';
import { sayer, type Copy } from './words';

const props = defineProps<{ health: Health; copy: Copy; timezone: string; wide?: boolean }>();

const say = computed(() => sayer(props.copy));
const open = ref(false);
const root = ref<HTMLElement | null>(null);
const box = ref<HTMLElement | null>(null);
useDialog(open, box, () => (open.value = false), { modal: false });

const SIGNS = { verified: '✓', drift: '◷', renewing: '◌', unchecked: '◌' } as const;

const when = (us: number | null): string =>
    us === null ? '' : moment(us, props.timezone, say.value);

const families = computed(() =>
    props.health.families
        .map((family) => say.value(`family.${family}.name`))
        .filter((name) => name !== '')
        .join(', '),
);

const words = computed(() => {
    const { state, checked_at_us, clean_at_us, renewing } = props.health;
    switch (state) {
        case 'verified':
            return {
                name: say.value(props.wide ? 'badge.verified' : 'badge.verified_short'),
                at: say.value('badge.verified_at', { time: when(checked_at_us) }),
                title: say.value('badge.means'),
                text: say.value('badge.verified_text', { time: when(checked_at_us) }),
            };
        case 'drift':
            return {
                name: say.value(props.wide ? 'badge.drift' : 'badge.drift_short'),
                at:
                    clean_at_us === null
                        ? say.value('badge.drift_never')
                        : say.value('badge.drift_at', { time: when(clean_at_us) }),
                title: say.value('badge.drift_title'),
                text: say.value('badge.drift_text', { families: families.value }),
            };
        case 'renewing':
            return {
                name: say.value('badge.renewing'),
                at: say.value('badge.renewing_at', { time: when(renewing?.since_us ?? null) }),
                title: say.value('badge.renewing_title'),
                text: say.value('badge.renewing_text'),
            };
        default:
            return {
                name: say.value('badge.unchecked'),
                at: say.value('badge.unchecked_at'),
                title: say.value('badge.unchecked_title'),
                text: say.value('badge.unchecked_text'),
            };
    }
});

function onFocusOut(event: FocusEvent): void {
    if (event.relatedTarget instanceof Node && !root.value?.contains(event.relatedTarget)) {
        open.value = false;
    }
}
</script>

<template>
    <div
        ref="root"
        class="rp-badge"
        :class="[health.state, { wide }]"
        data-testid="verified-badge"
        :data-state="health.state"
        @focusout="onFocusOut"
    >
        <button
            type="button"
            class="rp-badge-b"
            :aria-expanded="open"
            :title="say('badge.means')"
            @click="open = !open"
        >
            <span aria-hidden="true">{{ SIGNS[health.state] }}</span>
            <b>{{ words.name }}</b>
            <span v-if="wide" class="rp-badge-at">{{ words.at }}</span>
        </button>
        <div
            v-if="open"
            ref="box"
            class="rp-badge-box"
            role="group"
            :aria-label="words.title"
            tabindex="-1"
            data-testid="verified-badge-means"
        >
            <b>{{ words.title }}</b>
            <p v-if="!wide" class="rp-badge-when">{{ words.at }}</p>
            <p>{{ words.text }}</p>
            <template v-if="health.renewing">
                <div
                    class="rp-badge-bar"
                    role="progressbar"
                    :aria-label="words.title"
                    :aria-valuenow="health.renewing.percent"
                    aria-valuemin="0"
                    aria-valuemax="100"
                >
                    <i :style="{ width: health.renewing.percent + '%' }"></i>
                </div>
                <p>{{ say('badge.renewing_done', { percent: health.renewing.percent }) }}</p>
            </template>
        </div>
    </div>
</template>

<style>
.rp-badge {
    --badge-bg: var(--ds-status-closed-bg);
    --badge-fg: var(--ds-status-closed-fg);
    position: relative;
    min-width: 0;
}
.rp-badge.verified {
    --badge-bg: var(--ds-success-bg);
    --badge-fg: var(--ds-success-text);
}
.rp-badge.drift {
    --badge-bg: var(--ds-warn-bg);
    --badge-fg: var(--ds-warn-text);
}
.rp-badge-b {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    min-height: 30px;
    padding: 4px 13px;
    border: 1px solid color-mix(in srgb, var(--badge-fg) 28%, var(--badge-bg));
    border-radius: 999px;
    background: var(--badge-bg);
    color: var(--badge-fg);
    font: inherit;
    font-size: 12px;
    text-align: start;
    cursor: pointer;
}
.rp-badge-box {
    position: absolute;
    inset-inline-end: 0;
    top: calc(100% + 6px);
    z-index: 30;
    width: min(400px, calc(100vw - 24px));
    padding: 12px 14px;
    border: 1px solid color-mix(in srgb, var(--badge-fg) 28%, var(--badge-bg));
    border-radius: 8px;
    background: var(--badge-bg);
    color: var(--badge-fg);
    font-size: 12px;
    box-shadow: 0 10px 28px color-mix(in srgb, var(--ds-text-ink) 18%, transparent);
    outline: none;
}
/* the good news is quiet: ink on paper, reversed, as drawn */
.rp-badge.verified .rp-badge-box {
    border-color: var(--ds-accent);
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
}
.rp-badge.renewing .rp-badge-box,
.rp-badge.unchecked .rp-badge-box {
    border-color: var(--ds-border);
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
}
.rp-badge-box p {
    margin: 6px 0 0;
}
.rp-badge-when {
    font-weight: 600;
}
.rp-badge-bar {
    height: 5px;
    margin-top: 8px;
    border-radius: 3px;
    background: var(--ds-inset-bg);
    overflow: hidden;
}
.rp-badge-bar i {
    display: block;
    height: 100%;
    background: var(--ds-text-muted);
}
@media (max-width: 1023px) {
    .rp-badge-b {
        min-height: 44px;
    }
    /* B5-S04 §C: on a phone the badge stands under the title, the first thing to read; the buttons stay beside the title */
    .rp-acts:has(> .rp-badge) {
        display: contents;
    }
    .rp-acts > .rp-badge {
        order: 1;
        flex-basis: 100%;
        padding-inline: 4px;
    }
}
@media (max-width: 639px) {
    .rp-badge.wide {
        width: 100%;
    }
    .rp-badge.wide .rp-badge-b {
        display: grid;
        grid-template-columns: auto 1fr;
        width: 100%;
        gap: 0 10px;
        padding: 10px 13px;
        border-radius: 8px;
    }
    .rp-badge.wide .rp-badge-at {
        grid-column: 2;
    }
    .rp-badge-box {
        inset-inline: auto 0;
    }
    .rp-badge.wide .rp-badge-box {
        position: static;
        width: auto;
        margin-top: 6px;
        box-shadow: none;
    }
}
</style>
