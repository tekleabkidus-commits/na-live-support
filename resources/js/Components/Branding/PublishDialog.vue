<script setup lang="ts">
// Doc 16 FR-04, SEC-01, BR-02 (B7-S19, B7-S20 §B): the one gate, for a new look and for an old one. The
// checks stand over the reach, and the reach over the name to type, so nobody types before they
// read. When something fails there is no name to type at all: a list of what to repair stands there.
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { ask, choice, text, type Texts } from '../Settings/screens';
import PairTable from './PairTable.vue';
import type { Draft, Finding, Report, Version } from './types';

const props = defineProps<{
    /** null: the draft is published. A version: that one is published again. */
    back: Version | null;
    report: Report | null;
    draft: Draft;
    live: Version | null;
    reach: { staff: number; widgets: number; sites: string[]; emails: number; languages: number };
    second: boolean;
    names: Record<string, string>;
    places: Record<string, string>;
    name: string;
    copy: Texts;
    shell: Texts;
    wide: boolean;
}>();
const emit = defineEmits<{
    close: [];
    again: [];
    go: [Finding];
    done: [{ history: Version[] } & Partial<Draft>];
    undo: [Version];
}>();
const d = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'dialog.' + key, vars);
const box = ref<HTMLDialogElement | null>(null);
const typed = ref('');
const busy = ref(false);
const problem = ref('');
const state = ref<'ask' | 'live' | 'waiting'>('ask');
const made = ref(0);
const before = ref<Version | null>(null);
const nobody = computed(() => d('nobody'));
const said = (v: Version): Record<string, string | number> => ({
    version: v.version,
    time: v.at,
    person: v.by ?? nobody.value,
});

const same = computed(() => !props.back && props.draft.desk.changes.length === 0);
const view = computed(() => {
    if (state.value !== 'ask') return state.value;
    if (props.report === null) return 'away';
    if (same.value) return 'same';
    return props.report.failures.length ? 'blocked' : 'ready';
});
const title = computed(() => {
    const version = props.back?.version ?? 0;
    return {
        live: d('live_title', { version: made.value }),
        waiting: d('waiting_title'),
        away: d('away_title'),
        same: d('title'),
        blocked: props.back ? d('back_no', { version }) : d('blocked'),
        ready: props.back ? d('back_title', { version }) : d('title'),
    }[view.value];
});
/** What has to be repaired, under the name of the check that found it (B7-S19 S13). */
const work = computed(() =>
    (props.report?.groups ?? [])
        .map((g) => ({ ...g, found: props.report!.failures.filter((f) => f.group === g.key) }))
        .filter((g) => g.found.length > 0),
);
/** Every pair that was measured, those that fail first (S02). */
const pairs = computed(() =>
    [...(props.report?.pairs ?? [])].sort((a, b) => Number(a.passes) - Number(b.passes)),
);
const right = computed(() => typed.value.trim().toLowerCase() === props.name.trim().toLowerCase());

/** B7-S19 S06: the gate waits while its guard is away, and asks again by itself. */
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(async () => {
    box.value?.showModal();
    await nextTick();
    box.value?.querySelector<HTMLElement>('h2')?.focus();
    timer = setInterval(() => {
        if (view.value === 'away') emit('again');
    }, 30_000);
});
onBeforeUnmount(() => clearInterval(timer));

async function publish(): Promise<void> {
    if (!right.value || busy.value) return;
    busy.value = true;
    before.value = props.live;
    const base = '/admin/settings/branding/';
    const r = props.back
        ? await ask(props.shell, 'POST', `${base}versions/${props.back.version}/publish`, {
              typed: typed.value,
          })
        : await ask(props.shell, 'POST', base + 'publish', {
              typed: typed.value,
              draft: props.draft.desk.id,
              revision: props.draft.desk.revision,
          });
    busy.value = false;
    problem.value = r.problem;
    if (!r.ok) {
        if (r.json.refusal_code !== 'typed') emit('again');
        return;
    }
    made.value = Number(r.json.version);
    state.value = r.json.state === 'waiting' ? 'waiting' : 'live';
    emit('done', r.json as unknown as { history: Version[] } & Partial<Draft>);
}
</script>

<template>
    <dialog
        ref="box"
        class="ask br-pub"
        :aria-label="title"
        :data-testid="'publish-' + view"
        @cancel.prevent="emit('close')"
    >
        <form class="ask-in" @submit.prevent="publish">
            <h2 class="ask-t" tabindex="-1">{{ title }}</h2>

            <template v-if="view === 'live'">
                <p>{{ d('live_body') }}</p>
                <p v-if="before" class="set-muted" data-testid="restore-point">
                    {{ d('live_back', said(before)) }}
                </p>
            </template>
            <p v-else-if="view === 'waiting'">{{ d('waiting_body') }}</p>
            <template v-else-if="view === 'away'">
                <p>{{ d('away_body') }}</p>
                <p class="br-noway">{{ d('no_way') }}</p>
            </template>
            <p v-else-if="view === 'same'">{{ d('same') }}</p>

            <template v-else-if="view === 'blocked' && report">
                <p>
                    {{
                        back ? d('back_no_body') : choice(d('blocked_body'), report.failures.length)
                    }}
                </p>
                <h3>{{ d('must', { count: report.failures.length }) }}</h3>
                <section v-for="g in work" :key="g.key" role="alert">
                    <h4>{{ g.label }}</h4>
                    <ul class="br-work">
                        <li v-for="f in g.found" :key="f.field" :data-testid="'must-' + f.group">
                            <span aria-hidden="true">✕</span>
                            <span
                                ><b>{{ f.title }}</b
                                ><br />{{ f.body }}</span
                            >
                            <button
                                v-if="!back"
                                type="button"
                                class="set-btn sm"
                                :aria-label="d('go') + ': ' + f.title"
                                @click="emit('go', f)"
                            >
                                {{ d('go') }}
                            </button>
                        </li>
                    </ul>
                </section>
                <details v-if="pairs.some((p) => !p.passes)" open data-testid="all-pairs">
                    <summary>{{ d('pairs', { count: pairs.length }) }}</summary>
                    <PairTable :pairs="pairs" :names="names" :places="places" :copy="copy" />
                </details>
                <template v-if="report.warnings.length">
                    <h3>{{ d('may', { count: report.warnings.length }) }}</h3>
                    <ul class="br-work">
                        <li v-for="f in report.warnings" :key="f.field">
                            <span aria-hidden="true">◈</span
                            ><span
                                ><b>{{ f.title }}</b
                                ><br />{{ f.body }}</span
                            >
                        </li>
                    </ul>
                </template>
                <p class="br-noway">{{ d('no_way') }}</p>
            </template>

            <template v-else-if="view === 'ready' && report">
                <template v-if="back">
                    <p v-if="live">{{ d('back_from', said(live)) }}</p>
                    <p>{{ d('back_into', said(back)) }}</p>
                    <p class="set-muted">
                        {{
                            d('back_note', {
                                next: (live?.version ?? 0) + 1,
                                version: live?.version ?? 0,
                            })
                        }}
                    </p>
                </template>
                <p v-else>
                    {{
                        choice(d('changes'), draft.desk.changes.length, { changes: draft.changed })
                    }}
                </p>
                <h3>
                    {{ d('checks') }}
                    <span class="set-chip">{{
                        d('all_clear', { count: report.groups.length })
                    }}</span>
                </h3>
                <ul class="br-checks">
                    <li v-for="g in report.groups" :key="g.key" :data-testid="'check-' + g.key">
                        <span aria-hidden="true">✓</span> <b>{{ g.label }}</b>
                        <span class="set-muted">{{ g.note }}</span>
                    </li>
                </ul>
                <details v-if="pairs.length" data-testid="all-pairs">
                    <summary>{{ d('pairs', { count: pairs.length }) }}</summary>
                    <PairTable :pairs="pairs" :names="names" :places="places" :copy="copy" />
                </details>
                <ul v-if="report.warnings.length" class="br-work">
                    <li v-for="f in report.warnings" :key="f.field">
                        <span aria-hidden="true">◈</span
                        ><span
                            ><b>{{ f.title }}</b
                            ><br />{{ f.body }}</span
                        >
                    </li>
                </ul>
                <h3>{{ d('reach') }}</h3>
                <p data-testid="reach">
                    {{
                        d('reach_body', {
                            staff: reach.staff,
                            emails: reach.emails,
                            languages: reach.languages,
                            widgets: reach.widgets,
                            sites: reach.sites.length
                                ? d('sites', { sites: reach.sites.join(', ') })
                                : '',
                        })
                    }}
                </p>
                <p class="set-muted">{{ d('reach_note') }}</p>
                <p v-if="!wide" class="set-narrow">{{ d('narrow') }}</p>
                <template v-else>
                    <p v-if="second" class="br-find">{{ d('second') }}</p>
                    <label class="ask-f">
                        <span>{{ d('type', { name }) }}</span>
                        <input
                            v-model="typed"
                            autocomplete="off"
                            autocapitalize="off"
                            spellcheck="false"
                            data-testid="publish-name"
                        />
                    </label>
                    <p class="set-muted">{{ d('audit') }} {{ d('no_plan') }}</p>
                </template>
            </template>

            <p v-if="problem" class="ask-p" role="alert" data-testid="publish-problem">
                ! {{ problem }}
            </p>
            <div class="ask-a">
                <button
                    type="button"
                    class="set-btn"
                    data-testid="publish-close"
                    @click="emit('close')"
                >
                    {{ view === 'ready' ? d('edit_on') : text(copy, 'close') }}
                </button>
                <button
                    v-if="view === 'away'"
                    type="button"
                    class="set-btn p"
                    @click="emit('again')"
                >
                    {{ d('try_now') }}
                </button>
                <button
                    v-else-if="view === 'blocked' && !back && report?.failures[0]"
                    type="button"
                    class="set-btn p"
                    data-testid="go-first"
                    @click="emit('go', report.failures[0])"
                >
                    {{ d('first') }}
                </button>
                <template v-else-if="view === 'live'">
                    <button
                        v-if="before"
                        type="button"
                        class="set-btn"
                        data-testid="undo"
                        @click="emit('undo', before)"
                    >
                        {{ d('back_to', { version: before.version }) }}
                    </button>
                    <a class="set-btn p" href="/">{{ d('see') }}</a>
                </template>
                <button
                    v-else-if="view === 'ready' && wide"
                    type="submit"
                    class="set-btn p"
                    :disabled="!right || busy"
                    :aria-busy="busy"
                    data-testid="publish-yes"
                >
                    {{
                        busy
                            ? d('publishing')
                            : second
                              ? d('yes_ask')
                              : back
                                ? d('back_yes', { version: back.version })
                                : d('yes')
                    }}
                </button>
            </div>
        </form>
    </dialog>
</template>
