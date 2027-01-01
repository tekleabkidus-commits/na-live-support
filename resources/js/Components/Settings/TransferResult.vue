<script setup lang="ts">
// B6-S15 O03, O06: what a run did. Three lists that are never mixed up, the reason why nothing was
// taken back, and the two ways on. On a phone it reads in full, and only its buttons are away.
import { computed, ref } from 'vue';
import { choice, text, type Texts } from './screens';
import type { Line, List } from './transfer';

const props = defineProps<{
    copy: Texts;
    list: List;
    may: boolean;
    busy: boolean;
    branding: boolean;
}>();
const emit = defineEmits<{ again: [string | null] }>();
const t = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, path, vars);

const n = computed(() => props.list.transfer.counts);
const rows = computed(() => props.list.groups.flatMap((g) => g.rows));
const applied = computed(() => rows.value.filter((r) => r.outcome === 'applied'));
const failed = computed(() => rows.value.filter((r) => r.outcome === 'failed'));
const waiting = computed(() => rows.value.filter((r) => r.ticked && r.outcome === null));
const unticked = computed(() =>
    rows.value.filter((r) => !r.ticked && (r.verdict === 'ready' || r.verdict === 'look')),
);
const blocked = computed(() => rows.value.filter((r) => r.verdict === 'blocked'));
const drafted = computed(() =>
    props.list.groups.some(
        (g) => g.group === 'branding' && g.rows.some((r) => r.outcome === 'applied'),
    ),
);
const title = computed(() => {
    if (props.list.transfer.state === 'stopped')
        return t('result.stopped', { at: n.value.applied + n.value.failed, all: n.value.ticked });
    return n.value.failed > 0
        ? t('result.finished_failed', { applied: n.value.applied, all: n.value.ticked })
        : choice(t('result.finished'), n.value.applied);
});
const open = ref(new Set<string>());
function fold(which: string): void {
    const next = new Set(open.value);
    if (next.has(which)) next.delete(which);
    else next.add(which);
    open.value = next;
}
interface Block {
    key: string;
    mark: string;
    tone: string;
    rows: Line[];
    title: string;
    body: string;
}
const blocks = computed<Block[]>(() =>
    [
        { key: 'applied', mark: '✓', tone: 'ok', rows: applied.value },
        { key: 'failed', mark: '✕', tone: 'bad', rows: failed.value },
        { key: 'waiting', mark: '◦', tone: '', rows: waiting.value },
        { key: 'unticked', mark: '⚠', tone: '', rows: unticked.value },
        { key: 'blocked', mark: '✕', tone: '', rows: blocked.value },
    ]
        .filter((b) => b.rows.length > 0)
        .map((b) => ({
            ...b,
            title: t('result.' + b.key, { count: b.rows.length }),
            body: t(`result.${b.key}_body`),
        })),
);
</script>

<template>
    <section class="tr" data-testid="transfer-result">
        <h2 class="tr-t">{{ title }}</h2>
        <p v-if="drafted" class="set-note">
            <span
                >{{ t('result.look') }}
                <a v-if="branding" class="set-link" href="/admin/settings/branding">{{
                    t('result.look_open')
                }}</a></span
            >
        </p>
        <div
            v-for="b in blocks"
            :key="b.key"
            class="set-card pad tr-b"
            :class="b.tone"
            :data-testid="'transfer-' + b.key"
        >
            <div class="tr-h">
                <h3>
                    <span aria-hidden="true">{{ b.mark }}</span> {{ b.title }}
                </h3>
                <button
                    v-if="b.key !== 'failed'"
                    type="button"
                    class="set-link"
                    :aria-expanded="open.has(b.key)"
                    @click="fold(b.key)"
                >
                    {{ t(open.has(b.key) ? 'result.hide' : 'result.show') }}
                </button>
                <button
                    v-if="b.key === 'waiting' && may"
                    type="button"
                    class="set-btn"
                    data-testid="transfer-go-on"
                    :disabled="busy"
                    @click="emit('again', null)"
                >
                    {{ choice(t('result.go_on'), b.rows.length) }}
                </button>
            </div>
            <p v-if="b.body" class="set-muted">{{ b.body }}</p>
            <ul v-if="b.key === 'failed' || open.has(b.key)">
                <li v-for="r in b.rows" :key="r.id">
                    <div>
                        <b>{{ r.label }}</b> <code v-if="r.label !== r.key">{{ r.key }}</code>
                        <p v-if="r.error" class="set-bad">{{ r.error }}</p>
                        <p v-else-if="b.key === 'blocked' && r.why" class="set-muted">
                            {{ r.why }}
                        </p>
                        <p v-if="r.audit" class="set-muted">
                            {{ t('result.entry', { id: r.audit.slice(-12) }) }}
                        </p>
                    </div>
                    <button
                        v-if="b.key === 'failed' && may"
                        type="button"
                        class="set-btn sm"
                        :aria-label="t('result.retry') + ': ' + r.label"
                        :disabled="busy"
                        data-testid="transfer-retry"
                        @click="emit('again', r.id)"
                    >
                        {{ t('result.retry') }}
                    </button>
                </li>
            </ul>
        </div>
        <p v-if="n.failed > 0 && n.applied > 0" class="set-note" data-testid="transfer-why">
            <span
                ><b>{{ t('result.why_title') }}</b> {{ t('result.why') }}</span
            >
        </p>
    </section>
</template>

<style>
.tr {
    display: grid;
    gap: 12px;
}
.tr-t {
    margin: 0;
    font-size: 17px;
}
.tr-b h3 {
    margin: 0;
    font-size: 14.5px;
}
.tr-b p {
    margin: 4px 0 0;
}
.tr-b.ok h3 {
    color: var(--ds-success-text);
}
.tr-b.bad h3 {
    color: var(--ds-danger-text);
}
.tr-h {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 14px;
}
.tr-h h3 {
    flex: 1;
}
.tr-b ul {
    margin: 10px 0 0;
    padding: 0;
    list-style: none;
}
.tr-b li {
    display: flex;
    gap: 12px;
    align-items: flex-start;
    justify-content: space-between;
    padding: 8px 0;
    border-block-start: 1px solid var(--ds-border-soft);
    overflow-wrap: anywhere;
}
.tr-b code {
    font-size: 11.5px;
    color: var(--ds-text-muted);
}
</style>
