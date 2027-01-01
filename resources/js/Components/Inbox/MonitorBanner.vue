<script setup lang="ts">
// Doc 15 FR-11 / B5-C08: a supervisor watches this chat. The page is the ordinary one; this strip says so and holds the
// two things a watcher does: whisper (an internal note, through the composer everybody uses) and stop. The customer is
// never told: watching sends nothing to the channel (Doc 02 BR-11).
export type Supervision = {
    agent: string;
    customer: string | null;
    whisper: boolean;
    t: Record<string, string>;
};
const props = defineProps<{ supervision: Supervision }>();
defineEmits<{ whisper: [] }>();

const fill = (text: string | undefined): string =>
    (text ?? '')
        .replace(':agent', props.supervision.agent)
        .replace(':customer', props.supervision.customer ?? '');
</script>

<template>
    <section
        class="mon"
        role="region"
        :aria-label="supervision.t.region"
        data-testid="monitor-banner"
    >
        <span class="mon-badge"><span aria-hidden="true">👁</span> {{ supervision.t.badge }}</span>
        <p>
            {{ fill(supervision.customer ? supervision.t.text : supervision.t.text_nobody) }}
            <span v-if="supervision.whisper" class="mon-hint">{{
                supervision.t.whisper_hint
            }}</span>
        </p>
        <div>
            <button
                v-if="supervision.whisper"
                type="button"
                data-testid="whisper"
                @click="$emit('whisper')"
            >
                {{ fill(supervision.t.whisper) }}
            </button>
            <a href="/reports/live" data-testid="monitor-stop">{{ supervision.t.stop }}</a>
        </div>
    </section>
</template>

<style scoped>
.mon {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px 12px;
    flex: none;
    margin: 8px 12px 0;
    padding: 8px 10px 8px 12px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 10px;
    background: var(--ds-panel-soft);
    color: var(--ds-text-primary);
    font-size: 12.5px;
}
.mon-badge {
    padding: 2px 9px;
    border-radius: 999px;
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
    font-size: 11px;
    font-weight: 600;
    white-space: nowrap;
}
.mon p {
    flex: 1 1 220px;
    margin: 0;
}
.mon-hint {
    display: block;
    color: var(--ds-text-muted);
    font-size: 11.5px;
}
.mon div {
    display: flex;
    flex-wrap: wrap;
    gap: 7px;
}
.mon :is(a, button) {
    display: inline-flex;
    align-items: center;
    min-height: 32px;
    padding: 0 12px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 7px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font: inherit;
    font-size: 12px;
    font-weight: 600;
    text-decoration: none;
    cursor: pointer;
}
.mon :is(a, button):hover {
    background: var(--ds-row-hover);
}
.mon :is(a, button):focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 2px;
}
@media (max-width: 767px) {
    .mon div {
        flex: 1 1 100%;
    }
    .mon :is(a, button) {
        flex: 1;
        justify-content: center;
        min-height: 44px;
    }
}
</style>
