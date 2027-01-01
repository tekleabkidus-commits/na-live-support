<script setup lang="ts">
// B6-S15 O02, O04 and its keyboard drawing: every change a file would make, by where it belongs.
// A row starts ticked only when nothing speaks against it. Arrow keys go from row to row across the
// groups, Space ticks, Shift and Space tick what is ready in the whole group, and what is read out
// carries the verdict with it, so nobody ticks a change whose consequence they were not told.
import { computed, nextTick, ref } from 'vue';
import { choice, text, type Texts } from './screens';
import { canTick, type Group, type Line } from './transfer';

const props = defineProps<{ copy: Texts; groups: Group[]; may: boolean }>();
const ticked = defineModel<Set<string>>({ required: true });
const t = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, path, vars);

const same = ref(false);
const differs = (g: Group): Line[] => g.rows.filter((r) => r.verdict !== 'same');
const shown = (g: Group): Line[] => (same.value ? g.rows : differs(g));
// Open from the start: the first group, and every one that has something to look at. The rest says how many.
const first = props.groups.find((g) => differs(g).length > 0)?.group;
const open = ref(
    new Set(
        props.groups
            .filter(
                (g) =>
                    g.group === first ||
                    g.rows.some((r) => r.verdict === 'look' || r.verdict === 'blocked'),
            )
            .map((g) => g.group),
    ),
);
const visible = computed(() => props.groups.filter((g) => shown(g).length > 0));
const rows = computed(() =>
    visible.value.filter((g) => open.value.has(g.group)).flatMap((g) => shown(g)),
);
const total = computed(() => props.groups.reduce((n, g) => n + differs(g).length, 0));
const sameCount = computed(() =>
    props.groups.reduce((n, g) => n + g.rows.length - differs(g).length, 0),
);

function put(ids: string[], on: boolean): void {
    const next = new Set(ticked.value);
    for (const id of ids) {
        if (on) next.add(id);
        else next.delete(id);
    }
    ticked.value = next;
}
function press(row: Line): void {
    if (props.may && canTick(row)) put([row.id], !ticked.value.has(row.id));
}
const ready = (g: Group): string[] => g.rows.filter((r) => r.verdict === 'ready').map((r) => r.id);
const state = (g: Group): 'true' | 'false' | 'mixed' => {
    const all = g.rows.filter(canTick);
    const on = all.filter((r) => ticked.value.has(r.id)).length;
    return on === 0 ? 'false' : on === all.length ? 'true' : 'mixed';
};
function pressGroup(g: Group): void {
    if (!props.may) return;
    const ids = ready(g);
    const all = ids.length > 0 && ids.every((id) => ticked.value.has(id));
    // What needs a look is ticked one by one, and never by a press on the whole group.
    put(all ? g.rows.map((r) => r.id) : ids, !all);
}
function fold(g: string): void {
    const next = new Set(open.value);
    if (next.has(g)) next.delete(g);
    else next.add(g);
    open.value = next;
}

const at = ref('');
const here = computed(() =>
    rows.value.some((r) => r.id === at.value) ? at.value : (rows.value[0]?.id ?? ''),
);
async function key(e: KeyboardEvent, row: Line, g: Group): Promise<void> {
    const i = rows.value.findIndex((r) => r.id === row.id);
    const to =
        e.key === 'ArrowDown'
            ? i + 1
            : e.key === 'ArrowUp'
              ? i - 1
              : e.key === 'Home'
                ? 0
                : e.key === 'End'
                  ? rows.value.length - 1
                  : null;
    if (to !== null) {
        e.preventDefault();
        const next = rows.value[to];
        if (!next) return;
        at.value = next.id;
        await nextTick();
        document.getElementById('tr-' + next.id)?.focus();
    } else if (e.key === ' ') {
        e.preventDefault();
        if (e.shiftKey) pressGroup(g);
        else press(row);
    }
}
const said = (row: Line): string =>
    t('list.row', {
        label: row.label,
        row: rows.value.findIndex((r) => r.id === row.id) + 1,
        rows: rows.value.length,
        now: row.now,
        incoming: row.incoming,
        verdict: t('verdict.' + row.verdict) + (row.why ? ': ' + row.why : ''),
    });
const headline = (g: Group): string => {
    const n = differs(g).length;
    const of = (v: string): number => g.rows.filter((r) => r.verdict === v).length;
    return [
        n === 0 ? t('list.group_same') : choice(t('list.group'), n),
        of('look') > 0 ? t('list.look', { count: of('look') }) : '',
        of('blocked') > 0 ? t('list.blocked', { count: of('blocked') }) : '',
    ]
        .filter(Boolean)
        .join(' · ');
};
const MARKS = { ready: '✓', look: '⚠', same: '=', blocked: '✕' } as const;
</script>

<template>
    <section class="set-card tl" data-testid="transfer-rows">
        <p class="set-muted tl-keys">{{ t('list.keys') }}</p>
        <table class="tl-t" :aria-rowcount="total">
            <thead>
                <tr>
                    <th scope="col"><span class="tl-sr">✓</span></th>
                    <th scope="col">{{ t('list.key') }}</th>
                    <th scope="col">{{ t('list.now') }}</th>
                    <th scope="col">{{ t('list.incoming') }}</th>
                    <th scope="col">{{ t('list.check') }}</th>
                </tr>
            </thead>
            <tbody v-for="g in visible" :key="g.group" :data-testid="'transfer-group-' + g.group">
                <tr class="tl-g">
                    <td>
                        <button
                            v-if="ready(g).length > 0"
                            type="button"
                            role="checkbox"
                            class="tl-box"
                            :class="state(g)"
                            :aria-checked="state(g)"
                            :aria-label="t('list.group_tick', { group: g.label })"
                            :disabled="!may"
                            @click="pressGroup(g)"
                        />
                    </td>
                    <th colspan="4" scope="colgroup">
                        <button
                            type="button"
                            class="tl-fold"
                            :aria-expanded="open.has(g.group)"
                            :aria-label="
                                t(open.has(g.group) ? 'list.close' : 'list.open', {
                                    group: g.label,
                                }) +
                                '. ' +
                                headline(g)
                            "
                            @click="fold(g.group)"
                        >
                            <span aria-hidden="true">{{ open.has(g.group) ? '▾' : '▸' }}</span>
                            {{ g.label }} <small>{{ headline(g) }}</small>
                        </button>
                    </th>
                </tr>
                <template v-if="open.has(g.group)">
                    <tr
                        v-for="row in shown(g)"
                        :key="row.id"
                        :class="['tl-r', row.verdict]"
                        :data-key="row.key"
                        @click="press(row)"
                    >
                        <td>
                            <button
                                :id="'tr-' + row.id"
                                type="button"
                                role="checkbox"
                                class="tl-box"
                                :class="ticked.has(row.id) ? 'true' : 'false'"
                                :aria-checked="ticked.has(row.id)"
                                :aria-disabled="!may || !canTick(row)"
                                :aria-label="said(row)"
                                :tabindex="row.id === here ? 0 : -1"
                                @click.stop="press(row)"
                                @focus="at = row.id"
                                @keydown="key($event, row, g)"
                            />
                        </td>
                        <td class="tl-k">
                            <b>{{ row.label }}</b
                            ><code v-if="row.label !== row.key">{{ row.key }}</code>
                        </td>
                        <td class="tl-v">{{ row.now }}</td>
                        <td class="tl-v in">{{ row.incoming }}</td>
                        <td class="tl-w">
                            <span class="tl-m" :class="row.verdict"
                                ><i aria-hidden="true">{{ MARKS[row.verdict] }}</i>
                                {{ row.why ?? t('verdict.' + row.verdict) }}</span
                            >
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
        <p v-if="sameCount > 0" class="tl-same">
            {{ choice(t('list.same'), sameCount) }}
            <button
                type="button"
                class="set-link"
                data-testid="transfer-same"
                @click="same = !same"
            >
                {{ t(same ? 'list.hide_same' : 'list.show_same') }}
            </button>
        </p>
    </section>
</template>

<style>
.tl {
    overflow-x: auto;
}
.tl-keys {
    margin: 0;
    padding: 10px 14px 0;
}
.tl-t {
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
}
.tl-t th,
.tl-t td {
    padding: 7px 10px;
    text-align: start;
    vertical-align: top;
    border-block-end: 1px solid var(--ds-border-soft);
    overflow-wrap: anywhere;
}
.tl-t thead th {
    font-size: 12px;
    color: var(--ds-text-muted);
}
.tl-t th:first-child,
.tl-t td:first-child {
    width: 46px;
}
.tl-t th:last-child {
    width: 28%;
}
.tl-sr {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip-path: inset(50%);
}
.tl-g > * {
    background: var(--ds-surface-sunken, var(--ds-row-hover));
}
.tl-t .tl-g > * {
    padding-block: 7px;
    vertical-align: middle;
}
.tl-fold {
    display: inline-flex;
    align-items: baseline;
    gap: 8px;
    min-height: 28px;
    border: 0;
    background: none;
    font: inherit;
    font-weight: 700;
    color: var(--ds-text-primary);
    cursor: pointer;
}
.tl-fold small {
    font-weight: 400;
    color: var(--ds-text-secondary);
}
.tl-r {
    cursor: pointer;
}
.tl-r.blocked,
.tl-r.same {
    cursor: default;
}
.tl-r:hover {
    background: var(--ds-row-hover);
}
.tl-box {
    position: relative;
    display: grid;
    place-items: center;
    width: 20px;
    height: 20px;
    padding: 0;
    border: 1.5px solid var(--ds-border-strong);
    border-radius: 5px;
    background: var(--ds-panel-bg);
    color: var(--ds-on-accent, var(--ds-panel-bg));
    cursor: pointer;
}
/* 24 px and more to press, whatever the square looks like. */
.tl-box::before {
    content: '';
    position: absolute;
    inset: -8px;
}
.tl-box.true,
.tl-box.mixed {
    background: var(--ds-text-primary);
    border-color: var(--ds-text-primary);
    color: var(--ds-panel-bg);
}
.tl-box.true::after {
    content: '✓';
    font-size: 13px;
    line-height: 1;
}
.tl-box.mixed::after {
    content: '–';
    line-height: 1;
}
.tl-box[aria-disabled='true'] {
    border-style: dashed;
    cursor: not-allowed;
}
.tl-k b {
    display: block;
    font-weight: 600;
}
.tl-k code {
    font-size: 11.5px;
    color: var(--ds-text-muted);
}
.tl-v {
    color: var(--ds-text-secondary);
}
.tl-v.in {
    color: var(--ds-text-primary);
    font-weight: 600;
}
.tl-r.same .tl-v.in {
    font-weight: 400;
}
.tl-m {
    display: inline-flex;
    gap: 6px;
    font-size: 13px;
}
.tl-m i {
    font-style: normal;
}
.tl-m.ready {
    color: var(--ds-success-text);
}
.tl-m.look {
    color: var(--ds-warning-text);
}
.tl-m.blocked {
    color: var(--ds-danger-text);
}
.tl-m.same {
    color: var(--ds-text-muted);
}
.tl-same {
    display: flex;
    gap: 10px;
    align-items: center;
    margin: 0;
    padding: 10px 14px;
    color: var(--ds-text-secondary);
}
</style>
