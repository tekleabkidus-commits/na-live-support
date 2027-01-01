<script setup lang="ts">
// B6-S13 L01 to L12: the switch board. Each card says what the module carries now, who moved it
// last and what waits behind it. The question before a flip is the server's, counted when the page
// was made; if the answer would be another one by now, the server asks the new question instead of
// flipping (L04, L06). While the switches cannot be read, nothing here can be moved (L10).
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AskDialog from '@/Components/Settings/AskDialog.vue';
import DependencyLines from '@/Components/Settings/DependencyLines.vue';
import SettingsShell, { type MenuRow } from '@/Components/Settings/SettingsShell.vue';
import { ask, text, useFresh, type Texts } from '@/Components/Settings/screens';

interface Confirm {
    title: string;
    lead: string | null;
    also: { title: string; body: string } | null;
    lines: string[];
    kept: string;
    typed: boolean;
    confirmed: string[];
    action: string;
}
interface Part {
    key: string;
    name: string;
    on: boolean;
    movable: boolean;
    text: string;
    stop: boolean;
    confirm: Confirm | null;
}
interface Card {
    key: string;
    name: string;
    on: boolean;
    movable: boolean;
    usage: string;
    provenance: string;
    reason: string | null;
    needs: string | null;
    went_with: string | null;
    waiting: { text: string; line: string } | null;
    parts: Part[];
    clauses: string[];
    kept: string;
    confirm: Confirm | null;
}

const props = defineProps<{
    copy: Texts;
    confirmCopy: Texts;
    shell: Texts;
    can: Record<string, boolean>;
    menu: MenuRow[];
    company: string;
    board: {
        modules: Card[];
        others: Part[];
        edges: { from: string; to: string; from_name: string; to_name: string; text: string }[];
        store_away: string | null;
    };
}>();
const t = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, path, vars);
const c = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.confirmCopy, path, vars);
const may = computed(
    () => props.can['features.toggle'] === true && props.board.store_away === null,
);

const asking = ref<{ key: string; name: string; on: boolean; confirm: Confirm } | null>(null);
const busy = ref(false);
const problem = ref('');
const done = ref('');
const failed = ref<{ key: string; name: string; on: boolean; why: string } | null>(null);

function open(key: string, name: string, on: boolean, confirm: Confirm | null): void {
    if (!confirm) return;
    problem.value = done.value = '';
    failed.value = null;
    asking.value = { key, name, on, confirm };
}
async function flip(given: { typed: string; reason: string }): Promise<void> {
    const a = asking.value;
    if (!a) return;
    busy.value = true;
    const r = await ask(props.shell, 'POST', '/admin/settings/flags/' + a.key, {
        on: a.on,
        reason: given.reason || null,
        confirmed: a.confirm.confirmed,
        typed: given.typed || null,
    });
    busy.value = false;
    const again = r.json.confirm as Confirm | null | undefined;
    if (!r.ok && again) {
        asking.value = { ...a, confirm: again };
        problem.value = r.problem;
        return;
    }
    asking.value = null;
    if (r.ok) done.value = c(a.on ? 'done_on' : 'done_off', { module: a.name });
    else failed.value = { ...a, why: r.problem };
    router.reload({ only: ['board', 'menu', 'backoffice_nav'] });
}
/** The card somebody points at or stands on: its lines are drawn. */
const near = ref('');
const home = ref<HTMLElement | null>(null);
useFresh(['board'], 15, () => asking.value !== null || busy.value);
const quick = (card: Card): Confirm | null => card.confirm;
const ways = computed(() => {
    const to = new Map<string, string[]>();
    for (const e of props.board.edges)
        to.set(e.to_name, [...(to.get(e.to_name) ?? []), e.from_name]);
    return [...to.entries()];
});
</script>

<template>
    <SettingsShell
        :shell="shell"
        :menu="menu"
        active="flags"
        :title="t('title')"
        :sub="t('sub')"
        chip="features.toggle"
        phone
        full
    >
        <template #actions>
            <a
                v-if="can['features.toggle']"
                class="set-btn"
                href="/admin/settings/stops"
                data-testid="all-stops"
                >{{ t('all_stops') }}</a
            >
        </template>

        <div v-if="board.store_away" class="set-note warn" role="alert" data-testid="store-away">
            <span aria-hidden="true">!</span>
            <span
                ><b>{{ t('store_title', { time: board.store_away }) }}</b
                ><br />{{ t('store_body') }} {{ t('store_frozen') }}</span
            >
        </div>
        <div class="set-note">
            <span aria-hidden="true">ⓘ</span>
            <span
                ><b>{{ company ? t('scope_title', { company }) : t('scope_title_plain') }}</b
                ><br />{{ t('scope_body') }}
                <a v-if="can['admin.roles.view']" class="set-link" href="/admin/roles">{{
                    t('scope_link')
                }}</a></span
            >
        </div>
        <p v-if="can['features.toggle'] !== true" class="set-note">{{ t('read_only') }}</p>
        <p v-if="done" class="set-good" role="status" data-testid="flag-done">{{ done }}</p>
        <div v-if="failed" class="set-bad" role="alert" data-testid="flag-failed">
            <b>{{ c(failed.on ? 'failed_on' : 'failed_off', { module: failed.name }) }}</b>
            {{ failed.why }} {{ c('failed_body') }}
        </div>

        <div ref="home" class="board" data-testid="flag-board">
            <DependencyLines :edges="board.edges" :board="home" :near="near" />
            <article
                v-for="card in board.modules"
                :id="card.key"
                :key="card.key"
                class="set-card mod"
                :class="{ off: !card.on }"
                :data-testid="'flag-' + card.key"
                @mouseenter="near = card.key"
                @mouseleave="near = ''"
                @focusin="near = card.key"
                @focusout="near = ''"
            >
                <div class="mod-h">
                    <div>
                        <h2>{{ card.name }}</h2>
                        <code>{{ card.key }}</code>
                    </div>
                    <span v-if="!card.on" class="set-chip bad">{{ t('off') }}</span>
                    <button
                        type="button"
                        role="switch"
                        class="sw big"
                        :aria-checked="card.on"
                        :aria-label="card.name"
                        :disabled="!may || !card.movable"
                        :data-testid="'switch-' + card.key"
                        @click="open(card.key, card.name, !card.on, quick(card))"
                    >
                        <span class="sw-k" aria-hidden="true" />
                    </button>
                </div>
                <div v-if="card.waiting" class="mod-w" data-testid="waiting">
                    <b>{{ card.waiting.text }}</b
                    ><br />{{ card.waiting.line }}
                </div>
                <p v-else class="mod-u">{{ card.usage }}</p>
                <p class="set-muted">
                    {{ card.provenance
                    }}<template v-if="card.reason"> · “{{ card.reason }}”</template>
                </p>
                <p v-if="card.needs || card.went_with" class="set-muted">
                    {{ [card.needs, card.went_with].filter(Boolean).join(' · ') }}
                </p>
                <div v-if="card.parts.length" class="mod-p">
                    <button
                        v-for="part in card.parts"
                        :key="part.key"
                        type="button"
                        class="set-chip"
                        :class="{ warn: part.stop && part.on }"
                        :disabled="!may || !part.movable"
                        :aria-pressed="part.on"
                        :data-testid="'part-' + part.key"
                        @click="open(part.key, part.name, !part.on, part.confirm)"
                    >
                        {{ part.text }}
                    </button>
                </div>
                <details class="mod-d">
                    <summary>{{ t('details') }}</summary>
                    <ol>
                        <li v-for="(clause, i) in card.clauses" :key="i">{{ clause }}</li>
                    </ol>
                    <p>
                        <b>{{ t('kept_title') }}</b
                        ><br />{{ card.kept }}
                    </p>
                    <p v-if="!card.parts.length" class="set-muted">{{ t('no_parts') }}</p>
                </details>
            </article>
        </div>

        <section class="set-card pad deps" data-testid="dependencies">
            <h2>{{ t('deps_title') }}</h2>
            <p v-if="!board.edges.length" class="set-muted">{{ t('deps_none') }}</p>
            <div v-for="[to, from] in ways" :key="to" class="deps-r" aria-hidden="true">
                <span class="deps-f"
                    ><span v-for="f in from" :key="f" class="set-chip">{{ f }}</span></span
                >
                <span class="set-muted">{{ t('arrow') }} ⟶</span>
                <span class="set-chip ok">{{ to }}</span>
            </div>
            <div v-if="board.edges.length">
                <b>{{ t('deps_text') }}</b>
                <ul>
                    <li v-for="e in board.edges" :key="e.from + e.to">{{ e.text }}</li>
                </ul>
            </div>
        </section>

        <section v-if="board.others.length" class="set-card pad deps">
            <h2>{{ t('other_title') }}</h2>
            <p v-for="o in board.others" :key="o.key">
                {{ o.text }}
                <span v-if="!o.movable && !board.store_away" class="set-chip"
                    >🔒 {{ t('part_platform') }}</span
                >
            </p>
        </section>

        <AskDialog
            v-if="asking"
            :key="asking.key + asking.confirm.confirmed.join()"
            :title="asking.confirm.title"
            :yes="asking.confirm.action"
            :no="c('cancel')"
            :danger="!asking.on"
            :busy="busy"
            :problem="problem"
            :word="asking.confirm.typed ? 'CLOSE ALL' : null"
            :word-label="c('last_type')"
            :reason-label="c('reason')"
            full
            testid="flag-confirm"
            @no="asking = null"
            @yes="flip"
        >
            <p v-if="asking.confirm.lead" class="set-bad">
                <b>{{ asking.confirm.lead }}</b>
            </p>
            <div v-if="asking.confirm.also" class="set-note warn">
                <span
                    ><b>{{ asking.confirm.also.title }}</b
                    ><br />{{ asking.confirm.also.body }}</span
                >
            </div>
            <ul v-if="asking.confirm.lines.length" class="dots">
                <li v-for="(line, i) in asking.confirm.lines" :key="i">{{ line }}</li>
            </ul>
            <p>{{ asking.confirm.kept }}</p>
        </AskDialog>
    </SettingsShell>
</template>

<style scoped>
.board {
    position: relative;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 12px;
}
.mod {
    padding: 14px;
    display: grid;
    gap: 8px;
    align-content: start;
    scroll-margin-top: 16px;
}
.mod:target {
    outline: 2px solid var(--ds-focus-ring);
}
.mod p {
    margin: 0;
}
.mod.off {
    background: var(--ds-panel-soft);
}
.mod-h {
    display: flex;
    gap: 10px;
    align-items: flex-start;
}
.mod-h > div {
    flex: 1;
    min-width: 0;
}
.mod-u {
    font-weight: 500;
}
.mod-w {
    padding: 8px 10px;
    border-radius: 8px;
    background: var(--ds-warn-bg);
    color: var(--ds-warn-text);
}
.mod-p {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
.mod-p button.set-chip {
    font-family: inherit;
    cursor: pointer;
    min-height: 26px;
}
.mod-p button.set-chip:disabled {
    cursor: default;
}
.mod-d summary {
    cursor: pointer;
    font-size: 12px;
    color: var(--ds-text-secondary);
}
.mod-d ol,
.deps ul,
.dots {
    margin: 6px 0;
    padding-inline-start: 18px;
    display: grid;
    gap: 4px;
}
.deps {
    display: grid;
    gap: 10px;
}
.deps p {
    margin: 0;
}
.deps-r {
    display: flex;
    gap: 12px;
    align-items: center;
}
.deps-f {
    display: grid;
    gap: 4px;
}
@media (max-width: 767px) {
    .sw.big {
        min-height: 44px;
    }
    .sw.big .sw-k {
        width: 52px;
        height: 30px;
    }
    .sw.big .sw-k::after {
        width: 24px;
        height: 24px;
    }
    .mod-p button.set-chip {
        min-height: 44px;
        padding: 0 14px;
    }
}
</style>
