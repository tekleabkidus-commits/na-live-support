<script setup lang="ts">
// B5-D05 (B5-S03 §C, §D): how a board stands on a wall, with a preview of what the wall will show, drawn by the wall's
// own component. The pages are named parts of the board; without any, the board is cut to what a wall can hold.
// Applying asks first when a wall is on, because other people are looking at it.
import { computed, onMounted, ref, useId, watch } from 'vue';
import ConfirmBox from '../builder/ConfirmBox.vue';
import { call, sentence } from '../builder/api';
import { reading } from '../builder/layout';
import type { TvPage, TvSettings, Wall, Widget } from '../builder/types';
import { useBoardNumbers } from '../builder/useBoardNumbers';
import type { Ask } from '../shell/ask';
import { useDialog } from '../shell/useDialog';
import { lookUp, type Copy, type Say } from '../shell/words';
import type { ChartCopy, Panel } from '../types';
import type { WallView } from './types';
import WallList from './WallList.vue';
import WallMaker from './WallMaker.vue';
import WallStage from './WallStage.vue';

const props = defineProps<{
    boardId: string;
    name: string;
    widgets: Widget[];
    tv: TvSettings;
    version: number;
    mine: boolean;
    walls: Wall[];
    choices: { rotation: number[]; refresh: number[]; life: number[]; pages: number; rows: number };
    ask: Ask;
    charts: ChartCopy;
    timezone: string;
    title: (widget: Widget) => string;
    copy: Copy;
    say: Say;
}>();
const emit = defineEmits<{
    close: [];
    walls: [walls: Wall[]];
    applied: [tv: TvSettings, version: number];
}>();

const id = useId();
const box = ref<HTMLElement | null>(null);
const asking = ref(false);
useDialog(ref(true), box, () => emit('close'));

const draft = ref<TvSettings>(JSON.parse(JSON.stringify(props.tv)) as TvSettings);
const changed = computed(() => JSON.stringify(draft.value) !== JSON.stringify(props.tv));
const ordered = computed(() => reading(props.widgets));

/** The same cut as the server's (TvConfig::cut): as many rows to a page as can be read from four metres. */
const automatic = computed<TvPage[]>(() => {
    const pages: TvPage[] = [];
    let top = 0;
    for (const widget of ordered.value) {
        const last = pages[pages.length - 1];
        if (!last || widget.y + widget.h - top > props.choices.rows) {
            pages.push({ name: props.name, widgets: [widget.id] });
            top = widget.y;
        } else last.widgets.push(widget.id);
    }
    return pages;
});
const own = computed(() => draft.value.pages.length > 0);
const pages = computed(() => (own.value ? draft.value.pages : automatic.value));
const emptyPage = computed(
    () => own.value && pages.value.some((page) => page.widgets.length === 0),
);

function setPages(next: TvPage[]): void {
    draft.value = { ...draft.value, pages: next };
}
function takeOver(): void {
    setPages(
        automatic.value.map((page, i) => ({
            ...page,
            name: automatic.value.length > 1 ? `${props.name} ${i + 1}`.slice(0, 60) : page.name,
        })),
    );
}
function edit(at: number, part: Partial<TvPage>): void {
    setPages(draft.value.pages.map((page, i) => (i === at ? { ...page, ...part } : page)));
}
function move(at: number, by: -1 | 1): void {
    const next = [...draft.value.pages];
    const a = next[at];
    const b = next[at + by];
    if (!a || !b) return;
    next[at] = b;
    next[at + by] = a;
    setPages(next);
    shown.value = at + by;
}
function toggle(at: number, widget: string): void {
    const page = draft.value.pages[at];
    if (!page) return;
    edit(at, {
        widgets: page.widgets.includes(widget)
            ? page.widgets.filter((one) => one !== widget)
            : [...page.widgets, widget],
    });
}
const seconds = (count: number): string =>
    count < 60
        ? props.say('tvset.seconds', { count })
        : count === 60
          ? props.say('tvset.minutes_one')
          : props.say('tvset.minutes', { count: count / 60 });

// ── the preview: the same numbers and the same locks as on the wall ──
const shown = ref(0);
watch(pages, (now) => {
    if (shown.value >= now.length) shown.value = 0;
});
const { panels, load } = useBoardNumbers({
    stored: () => null,
    widgets: () => props.widgets,
    ask: () => props.ask,
    as: () => 'wall',
});
onMounted(() => load());
const preview = computed<WallView>(() => ({
    name: props.name,
    scope: 'All',
    timezone: props.timezone,
    version: 0,
    rotation_seconds: draft.value.rotation_seconds,
    refresh_seconds: draft.value.refresh_seconds,
    high_contrast: draft.value.high_contrast,
    reduce_motion: draft.value.reduce_motion,
    theme: draft.value.theme,
    range: { preset: props.ask.preset, from: props.ask.from, to: props.ask.to },
    pages: pages.value
        .map((page) => ({
            name: page.name || props.name,
            widgets: ordered.value
                .filter((widget) => page.widgets.includes(widget.id))
                .map(({ id: of, x, y, w, h, spec }) => ({ id: of, x, y, w, h, type: spec.type })),
        }))
        .filter((page) => page.widgets.length > 0),
}));
const seen = computed(
    () =>
        Object.fromEntries(
            Object.entries(panels.value).filter(([, panel]) => panel !== null),
        ) as Record<string, Panel>,
);
const clock = new Intl.DateTimeFormat('en-GB', {
    timeZone: props.timezone,
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
}).format(new Date());
const wallCopy = computed(() => (lookUp(props.copy, 'tv') ?? {}) as Copy);
const locked = computed(() =>
    ordered.value.filter((widget) => panels.value[widget.id]?.state === 'restricted'),
);

// ── apply ──
const busy = ref(false);
const error = ref('');
const done = ref(false);
const onAir = computed(() => props.walls.filter((wall) => wall.dashboard_id === props.boardId));

function apply(): void {
    if (onAir.value.length > 0) asking.value = true;
    else void applyNow();
}
async function applyNow(): Promise<void> {
    asking.value = false;
    busy.value = true;
    error.value = '';
    const answer = await call<{ version: number }>(
        'PUT',
        `/reports/dashboards/${props.boardId}/tv`,
        { version: props.version, tv: draft.value },
    );
    busy.value = false;
    if (!answer.ok) {
        error.value = sentence(
            answer.refusal,
            props.say('page.load_failed'),
            props.say('page.signed_out'),
        );
        return;
    }
    done.value = true;
    emit('applied', JSON.parse(JSON.stringify(draft.value)) as TvSettings, answer.data.version);
}
watch(draft, () => (done.value = false), { deep: true });
</script>

<template>
    <Teleport to="body">
        <div class="rp-veil rb-center" @click.self="emit('close')">
            <div
                ref="box"
                class="rb-dialog is-tv-set"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="`${id}-t`"
                tabindex="-1"
                data-testid="tv-dialog"
            >
                <header class="rb-dialog-h">
                    <h2 :id="`${id}-t`">{{ say('tvset.title') }}</h2>
                    <span v-if="onAir.some((wall) => wall.on_air)" class="rb-badge is-good"
                        ><span aria-hidden="true">●</span> {{ say('walls.on_air') }}</span
                    >
                    <button
                        type="button"
                        class="rp-x"
                        :aria-label="say('walls.close')"
                        @click="emit('close')"
                    >
                        <span aria-hidden="true">✕</span>
                    </button>
                </header>

                <section class="rb-tv-pre">
                    <h3 class="rb-label">{{ say('tvset.preview') }}</h3>
                    <div class="rb-tv-view" data-testid="tv-preview">
                        <WallStage
                            :wall="preview"
                            :page="shown"
                            :panels="seen"
                            :charts="charts"
                            :copy="wallCopy"
                            :clock="clock"
                            :age="0"
                            :left="draft.rotation_seconds"
                            inert
                        />
                    </div>
                    <div v-if="locked.length" class="rb-note is-warn" data-testid="tv-locked">
                        <strong>{{
                            locked.length === 1
                                ? say('tvset.locked_one')
                                : say('tvset.locked', { count: locked.length })
                        }}</strong>
                        <span>{{
                            say('tvset.locked_text', {
                                names: locked.map((widget) => `“${title(widget)}”`).join(', '),
                            })
                        }}</span>
                    </div>
                </section>

                <fieldset class="rb-tv-set" :disabled="!mine">
                    <legend class="rb-label">{{ say('tvset.pages') }}</legend>
                    <p v-if="!mine" class="rb-hint">{{ say('tvset.owner_only') }}</p>
                    <p v-else-if="!own" class="rb-hint">{{ say('tvset.auto') }}</p>
                    <ol class="rb-tv-pages">
                        <li v-for="(page, i) in pages" :key="i" :class="{ on: i === shown }">
                            <div class="rb-tv-page">
                                <button
                                    v-if="!own"
                                    type="button"
                                    class="rb-tv-name"
                                    @click="shown = i"
                                >
                                    {{ i + 1 }} · {{ page.name }}
                                </button>
                                <input
                                    v-else
                                    type="text"
                                    maxlength="60"
                                    :value="page.name"
                                    :aria-label="say('tvset.page_name', { number: i + 1 })"
                                    @focus="shown = i"
                                    @input="
                                        edit(i, {
                                            name: ($event.target as HTMLInputElement).value,
                                        })
                                    "
                                />
                                <template v-if="own">
                                    <button
                                        type="button"
                                        class="rb-move"
                                        :disabled="i === 0"
                                        :aria-label="say('tvset.page_up', { name: page.name })"
                                        @click="move(i, -1)"
                                    >
                                        <span aria-hidden="true">↑</span>
                                    </button>
                                    <button
                                        type="button"
                                        class="rb-move"
                                        :disabled="i === pages.length - 1"
                                        :aria-label="say('tvset.page_down', { name: page.name })"
                                        @click="move(i, 1)"
                                    >
                                        <span aria-hidden="true">↓</span>
                                    </button>
                                    <button
                                        type="button"
                                        class="rb-move"
                                        :aria-label="say('tvset.page_remove', { name: page.name })"
                                        @click="setPages(draft.pages.filter((_, at) => at !== i))"
                                    >
                                        <span aria-hidden="true">✕</span>
                                    </button>
                                </template>
                            </div>
                            <details v-if="own">
                                <summary>{{ say('tvset.page_widgets') }}</summary>
                                <label v-for="widget in ordered" :key="widget.id">
                                    <input
                                        type="checkbox"
                                        :checked="page.widgets.includes(widget.id)"
                                        @change="toggle(i, widget.id)"
                                    />
                                    {{ title(widget) }}
                                </label>
                            </details>
                            <p v-if="own && page.widgets.length === 0" class="rb-error">
                                {{ say('tvset.page_empty') }}
                            </p>
                        </li>
                    </ol>
                    <div class="rb-row">
                        <button
                            v-if="!own"
                            type="button"
                            class="rp-btn"
                            data-testid="tv-own-pages"
                            @click="takeOver"
                        >
                            {{ say('tvset.own') }}
                        </button>
                        <template v-else>
                            <button
                                v-if="pages.length < choices.pages"
                                type="button"
                                class="rp-btn"
                                @click="setPages([...draft.pages, { name: '', widgets: [] }])"
                            >
                                <span aria-hidden="true">+</span> {{ say('tvset.page_add') }}
                            </button>
                            <button type="button" class="rp-btn" @click="setPages([])">
                                {{ say('tvset.back_auto') }}
                            </button>
                        </template>
                    </div>

                    <div class="rb-two">
                        <label class="rb-field">
                            <span class="rb-label">{{ say('tvset.rotate') }}</span>
                            <select v-model="draft.rotation_seconds" data-testid="tv-rotate">
                                <option v-for="one in choices.rotation" :key="one" :value="one">
                                    {{ seconds(one) }}
                                </option>
                            </select>
                        </label>
                        <label class="rb-field">
                            <span class="rb-label">{{ say('tvset.refresh') }}</span>
                            <select v-model="draft.refresh_seconds" data-testid="tv-refresh">
                                <option v-for="one in choices.refresh" :key="one" :value="one">
                                    {{ seconds(one) }}
                                </option>
                            </select>
                        </label>
                    </div>
                    <label class="rb-field">
                        <span class="rb-label">{{ say('tvset.theme') }}</span>
                        <select v-model="draft.theme" data-testid="tv-theme">
                            <option value="dark">{{ say('tvset.theme_dark') }}</option>
                            <option value="light">{{ say('tvset.theme_light') }}</option>
                        </select>
                    </label>
                    <label class="rb-switch">
                        <input
                            v-model="draft.high_contrast"
                            type="checkbox"
                            role="switch"
                            data-testid="tv-contrast"
                        />
                        <span>{{ say('tvset.contrast') }}</span>
                    </label>
                    <label class="rb-switch">
                        <input
                            v-model="draft.reduce_motion"
                            type="checkbox"
                            role="switch"
                            data-testid="tv-still"
                        />
                        <span>{{ say('tvset.still') }}</span>
                    </label>
                    <p v-if="error" class="rb-error" role="alert">{{ error }}</p>
                    <div v-if="mine" class="rb-ask-b">
                        <span v-if="done && !changed" role="status">{{
                            say('tvset.applied')
                        }}</span>
                        <button
                            type="button"
                            class="rp-btn p"
                            :disabled="busy || !changed || emptyPage"
                            data-testid="tv-apply"
                            @click="apply"
                        >
                            {{ say('tvset.apply') }}
                        </button>
                    </div>
                </fieldset>

                <section class="rb-tv-walls">
                    <h3 class="rb-label">{{ say('walls.title') }}</h3>
                    <p class="rb-hint">{{ say('walls.sub') }}</p>
                    <WallList
                        :walls="walls"
                        :timezone="timezone"
                        :say="say"
                        @ended="
                            (gone: string) =>
                                emit(
                                    'walls',
                                    walls.filter((wall) => wall.id !== gone),
                                )
                        "
                    />
                    <h3 class="rb-label">{{ say('walls.new') }}</h3>
                    <WallMaker
                        :dashboard-id="boardId"
                        :life="choices.life"
                        :say="say"
                        @opened="emit('walls', $event)"
                    />
                </section>
            </div>
        </div>
        <ConfirmBox
            v-if="asking"
            :title="say('ask.tv_title')"
            :text="
                say('ask.tv_text', {
                    pages: pages.length,
                    seconds: draft.rotation_seconds,
                    walls: say('ask.tv_walls', {
                        names: onAir.map((wall) => wall.label).join(', '),
                    }),
                })
            "
            :badge="say('ask.others')"
            :verb="say('ask.tv')"
            :cancel="say('ask.cancel')"
            :busy="busy"
            @yes="applyNow"
            @no="asking = false"
        />
    </Teleport>
</template>
