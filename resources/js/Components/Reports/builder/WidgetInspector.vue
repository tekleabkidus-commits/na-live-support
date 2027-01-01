<script setup lang="ts">
// B5-H03 … H06, H10, H14: everything about one widget. It offers what the registry lets through for this widget and
// nothing else: no greyed-out choice, no message about a wrong one. When the dictionary cannot be read it offers nothing.
import { computed, ref, watch } from 'vue';
import BandsEditor from './BandsEditor.vue';
import MetricPicker from './MetricPicker.vue';
import StepControl from './StepControl.vue';
import ValueChoice from '../filters/ValueChoice.vue';
import type { Say } from '../shell/words';
import { canStep, COLUMNS } from './layout';
import type { Band, Entry, FilterNames, Grid, Offer, Place, Spec, Widget } from './types';

const props = defineProps<{
    widget: Widget;
    widgets: Widget[];
    offer: Offer | null;
    /** The dictionary or the offer could not be read. */
    failed: boolean;
    dictionary: Map<string, Entry>;
    names: FilterNames;
    grid: Grid;
    faults: { code: string; text: string }[];
    phone: boolean;
    say: Say;
    pages: Say;
}>();
const emit = defineEmits<{
    spec: [spec: Spec];
    place: [place: Partial<Place>];
    step: [direction: -1 | 1];
    named: [dimension: string, values: { id: string; label: string; deleted: boolean }[]];
    remove: [];
    close: [];
    retry: [];
}>();

const spec = computed(() => props.widget.spec);
const feed = computed(() => spec.value.type === 'activity_feed');
const lead = computed(() => props.dictionary.get(spec.value.metrics[0] ?? ''));
const beside = computed(() => spec.value.metrics.slice(1));
const tier = computed(() => (feed.value ? 'realtime' : lead.value?.tier));

/** null = no list is open · 'first' = the leading number · 'more' = one beside it */
const picking = ref<'first' | 'more' | null>(null);
/** A number that must not stand alone, waiting for the person's answer (BR-05). */
const alone = ref<Entry | null>(null);
const choosing = ref<string | null>(null);
watch(
    () => props.widget.id,
    () => {
        picking.value =
            props.widget.spec.metrics.length === 0 && !feed.value && !props.phone ? 'first' : null;
        alone.value = null;
        choosing.value = null;
    },
    { immediate: true },
);

const entries = (keys: { key: string; base: string }[]): Entry[] => {
    const seen = new Set<string>();
    return keys.flatMap(({ key, base }) => {
        const entry = props.dictionary.get(key);
        if (!entry || seen.has(base)) return []; // median and p90 are one line here and two buttons below
        seen.add(base);
        return [entry];
    });
};
const firsts = computed(() => entries(props.offer?.first ?? []));
const mores = computed(() => entries(props.offer?.more ?? []));

function change(part: Partial<Spec>): void {
    emit('spec', { ...spec.value, ...part });
}
function pick(key: string): void {
    const entry = props.dictionary.get(key);
    if (!entry) return;
    if (picking.value === 'more') {
        picking.value = null;
        change({
            metrics: [
                ...new Set([...spec.value.metrics, key, ...entry.companions.map((one) => one.key)]),
            ],
        });
        return;
    }
    picking.value = null;
    if (entry.companions.length) alone.value = entry;
    else change({ metrics: [key], options: { ...spec.value.options, sort: undefined } });
}
function together(): void {
    if (!alone.value) return;
    const keys = [alone.value.key, ...alone.value.companions.map((one) => one.key)];
    alone.value = null;
    change({ metrics: keys });
}
function other(): void {
    alone.value = null;
    picking.value = 'first';
}

// ── filters ──
const chosen = computed(() =>
    Object.entries(spec.value.filters ?? {}).map(([dimension, ids]) => ({
        dimension,
        name: props.pages(`filter.dim.${dimension}`),
        values: ids.map((id) => ({
            dimension,
            id,
            label: props.names[dimension]?.[id]?.label ?? id,
            deleted: props.names[dimension]?.[id]?.deleted ?? false,
        })),
    })),
);
const addable = computed(() =>
    (props.offer?.filters ?? []).filter(
        (dimension) => !(dimension in (spec.value.filters ?? {})) && dimension !== 'currency',
    ),
);
function filter(
    dimension: string,
    values: { id: string; label: string; deleted: boolean }[],
): void {
    choosing.value = null;
    emit('named', dimension, values);
    const next = { ...spec.value.filters };
    if (values.length) next[dimension] = values.map((one) => one.id);
    else delete next[dimension];
    change({ filters: next });
}

const compares = ['none', 'previous', 'year'];
const rowCounts = [5, 10, 20, 50, 100];
const least = computed<[number, number]>(() => props.grid.sizes[spec.value.type]?.min ?? [2, 2]);
/** Which way the widget can still go, and grow. */
const room = computed(() => {
    const { x, w, h } = props.widget;
    return {
        left: x > 0,
        right: x + w < COLUMNS,
        narrower: w > least.value[0],
        wider: w < COLUMNS,
        lower: h > least.value[1],
        taller: h < 16,
    };
});
const upOk = computed(() => canStep(props.widgets, props.widget.id, -1));
const downOk = computed(() => canStep(props.widgets, props.widget.id, 1));
const what = (key: string, more: boolean): string =>
    props.say(more ? 'inspect.greater' : 'inspect.less', { what: props.say(`inspect.${key}`) });
</script>

<template>
    <div class="rb-inspect" data-testid="inspector">
        <header class="rb-inspect-h">
            <div>
                <h2>{{ say(`type.${spec.type}`) }}</h2>
                <p>
                    {{
                        say('inspect.place', {
                            row: widget.y + 1,
                            from: widget.x + 1,
                            to: widget.x + widget.w,
                        })
                    }}
                </p>
            </div>
            <button
                type="button"
                class="rp-x"
                :aria-label="phone ? say('phone.back') : say('inspect.close')"
                data-testid="inspector-close"
                @click="emit('close')"
            >
                <span aria-hidden="true">✕</span>
            </button>
        </header>

        <div v-if="faults.length" class="rb-block" role="alert" data-testid="widget-faults">
            <p class="rb-error">{{ say('inspect.faults') }}</p>
            <p v-for="fault in faults" :key="fault.code + fault.text" class="rb-hint">
                {{ fault.text }}
            </p>
        </div>

        <!-- the dictionary cannot be read: nothing is offered instead of a guess -->
        <div v-if="failed" class="rb-warn" role="alert" data-testid="dictionary-failed">
            <strong><span aria-hidden="true">▲</span> {{ say('inspect.unreachable') }}</strong>
            <p>{{ say('inspect.unreachable_text') }}</p>
            <button type="button" class="rp-btn" @click="emit('retry')">
                {{ say('page.retry') }}
            </button>
        </div>

        <!-- H10: the honest triad, refused alone and offered whole -->
        <div v-if="alone" class="rb-warn" role="alert" data-testid="triad-ask">
            <strong
                ><span aria-hidden="true">◷</span>
                {{ say('triad.title', { name: alone.label }) }}</strong
            >
            <p>{{ say('triad.text') }}</p>
            <ul class="rb-triad">
                <li>
                    <span aria-hidden="true">✓</span> {{ alone.label }}
                    <i>{{ say('triad.chosen') }}</i>
                </li>
                <li v-for="one in alone.companions" :key="one.key">
                    <span aria-hidden="true">+</span> {{ one.label }}
                    <i>{{ say('triad.added') }}</i>
                </li>
            </ul>
            <div class="rb-row">
                <button type="button" class="rp-btn p" data-testid="triad-all" @click="together">
                    {{ say('triad.all') }}
                </button>
                <button type="button" class="rp-btn" data-testid="triad-other" @click="other">
                    {{ say('triad.other') }}
                </button>
            </div>
        </div>

        <template v-if="!feed && !alone">
            <div class="rb-block">
                <p class="rb-label">{{ say('inspect.metric') }}</p>
                <button
                    v-if="picking !== 'first'"
                    type="button"
                    class="rb-chosen"
                    :disabled="!offer"
                    data-testid="metric-open"
                    @click="picking = 'first'"
                >
                    <span aria-hidden="true">⌕</span>
                    <span class="rb-chosen-n">{{ lead?.label ?? say('inspect.pick') }}</span>
                    <span aria-hidden="true">›</span>
                </button>
                <MetricPicker
                    v-else-if="offer"
                    :entries="firsts"
                    :chosen="spec.metrics[0]"
                    :say="say"
                    :pages="pages"
                    @pick="pick"
                    @close="picking = null"
                />
                <p v-if="lead && picking !== 'first'" class="rb-hint">{{ lead.sentence }}</p>
            </div>
        </template>

        <template v-if="!feed && !alone && lead">
            <div v-if="offer?.ways.length" class="rb-block">
                <p :id="`${widget.id}-ways`" class="rb-label">{{ say('inspect.aggregation') }}</p>
                <div class="rb-row" role="group" :aria-labelledby="`${widget.id}-ways`">
                    <button
                        v-for="way in offer.ways"
                        :key="way.key"
                        type="button"
                        class="rp-btn"
                        :class="{ p: way.key === spec.metrics[0] }"
                        :aria-pressed="way.key === spec.metrics[0]"
                        :data-way="way.key"
                        @click="change({ metrics: [way.key, ...beside] })"
                    >
                        {{ way.how }}
                    </button>
                </div>
                <p class="rb-hint">{{ say('inspect.aggregation_note') }}</p>
            </div>

            <div v-if="beside.length || mores.length" class="rb-block">
                <p class="rb-label">{{ say('inspect.more') }}</p>
                <ul class="rb-beside">
                    <li v-for="key in beside" :key="key">
                        <span>{{ dictionary.get(key)?.full_label ?? key }}</span>
                        <button
                            v-if="offer?.removable.includes(key)"
                            type="button"
                            class="rp-x"
                            :aria-label="
                                say('inspect.more_remove', {
                                    name: dictionary.get(key)?.label ?? key,
                                })
                            "
                            @click="change({ metrics: spec.metrics.filter((one) => one !== key) })"
                        >
                            <span aria-hidden="true">✕</span>
                        </button>
                        <i v-else>{{ say('inspect.more_stays') }}</i>
                    </li>
                </ul>
                <MetricPicker
                    v-if="picking === 'more'"
                    :entries="mores"
                    :say="say"
                    :pages="pages"
                    @pick="pick"
                    @close="picking = null"
                />
                <button
                    v-else-if="mores.length"
                    type="button"
                    class="rp-btn"
                    data-testid="metric-more"
                    @click="picking = 'more'"
                >
                    <span aria-hidden="true">+</span> {{ say('inspect.more_add') }}
                </button>
            </div>

            <div v-if="offer && offer.by.length" class="rb-block">
                <label class="rb-field">
                    <span class="rb-label">{{ say('inspect.by') }}</span>
                    <select
                        :value="spec.by?.[0] ?? ''"
                        data-testid="by"
                        @change="
                            change({
                                by: [($event.target as HTMLSelectElement).value].filter(Boolean),
                            })
                        "
                    >
                        <option v-if="offer.no_by" value="">{{ say('inspect.nothing') }}</option>
                        <option v-for="one in offer.by" :key="one" :value="one">
                            {{ pages(`filter.dim.${one}`) }}
                        </option>
                    </select>
                </label>
                <label v-if="spec.by?.length && offer.then_by.length" class="rb-field">
                    <span class="rb-label">{{ say('inspect.then_by') }}</span>
                    <select
                        :value="spec.by?.[1] ?? ''"
                        data-testid="then-by"
                        @change="
                            change({
                                by: [
                                    spec.by?.[0] ?? '',
                                    ($event.target as HTMLSelectElement).value,
                                ].filter(Boolean),
                            })
                        "
                    >
                        <option value="">{{ say('inspect.nothing') }}</option>
                        <option v-for="one in offer.then_by" :key="one" :value="one">
                            {{ pages(`filter.dim.${one}`) }}
                        </option>
                    </select>
                </label>
            </div>
        </template>

        <div v-if="(lead || feed) && !alone" class="rb-block" data-testid="tier">
            <p class="rb-label">{{ say('inspect.tier') }}</p>
            <p class="rb-fixed">
                <strong>{{ say(`inspect.tier_${tier}`) }}</strong>
                <span>{{ say('inspect.tier_set') }}</span>
            </p>
            <p class="rb-hint">{{ say('inspect.tier_note') }}</p>
        </div>

        <template v-if="!feed && !alone && lead">
            <div v-if="chosen.length || addable.length" class="rb-block">
                <p class="rb-label">{{ say('inspect.filters') }}</p>
                <div v-for="one in chosen" :key="one.dimension" class="rb-filter">
                    <button
                        type="button"
                        class="rb-chosen"
                        :aria-expanded="choosing === one.dimension"
                        :data-filter="one.dimension"
                        @click="choosing = choosing === one.dimension ? null : one.dimension"
                    >
                        <span class="rb-chosen-n"
                            >{{ one.name }}:
                            <template v-for="(value, i) in one.values" :key="value.id"
                                ><span :class="{ 'is-gone': value.deleted }">{{ value.label }}</span
                                ><em v-if="value.deleted"> ({{ say('inspect.filter_gone') }})</em
                                ><span v-if="i < one.values.length - 1">, </span></template
                            ></span
                        >
                    </button>
                    <button
                        type="button"
                        class="rp-x"
                        :aria-label="say('inspect.filter_remove', { name: one.name })"
                        @click="filter(one.dimension, [])"
                    >
                        <span aria-hidden="true">✕</span>
                    </button>
                    <ValueChoice
                        v-if="choosing === one.dimension"
                        class="rb-values"
                        :dimension="one.dimension"
                        :name="one.name"
                        :chosen="one.values"
                        :say="pages"
                        @apply="filter(one.dimension, $event)"
                    />
                </div>
                <ValueChoice
                    v-if="choosing && addable.includes(choosing)"
                    :key="choosing"
                    class="rb-values"
                    :dimension="choosing"
                    :name="pages(`filter.dim.${choosing}`)"
                    :chosen="[]"
                    :say="pages"
                    @apply="filter(choosing ?? '', $event)"
                />
                <select
                    v-if="addable.length"
                    :value="choosing && addable.includes(choosing) ? choosing : ''"
                    :aria-label="say('inspect.filter_add')"
                    data-testid="filter-add"
                    @change="choosing = ($event.target as HTMLSelectElement).value || null"
                >
                    <option value="">{{ say('inspect.filter_add') }}</option>
                    <option v-for="one in addable" :key="one" :value="one">
                        {{ pages(`filter.dim.${one}`) }}
                    </option>
                </select>
            </div>

            <BandsEditor
                v-if="spec.type === 'kpi_card' && spec.metrics.length === 1"
                class="rb-block"
                :bands="spec.options?.targets ?? []"
                :unit="lead.unit"
                :better="offer?.better ?? 'none'"
                :say="say"
                @change="
                    (bands: Band[]) => change({ options: { ...spec.options, targets: bands } })
                "
            />

            <div v-if="offer?.compares" class="rb-block">
                <label class="rb-field">
                    <span class="rb-label">{{ say('inspect.compare') }}</span>
                    <select
                        :value="spec.compare ?? 'none'"
                        data-testid="compare"
                        @change="change({ compare: ($event.target as HTMLSelectElement).value })"
                    >
                        <option v-for="one in compares" :key="one" :value="one">
                            {{ pages(`compare.${one}`) }}
                        </option>
                    </select>
                </label>
            </div>

            <div
                v-if="spec.type === 'table' || spec.type === 'leaderboard' || spec.type === 'bar'"
                class="rb-block rb-two"
            >
                <label v-if="spec.metrics.length > 1" class="rb-field">
                    <span class="rb-label">{{ say('inspect.sort') }}</span>
                    <select
                        :value="spec.options?.sort ?? spec.metrics[0]"
                        @change="
                            change({
                                options: {
                                    ...spec.options,
                                    sort: ($event.target as HTMLSelectElement).value,
                                },
                            })
                        "
                    >
                        <option v-for="key in spec.metrics" :key="key" :value="key">
                            {{ dictionary.get(key)?.label ?? key }}
                        </option>
                    </select>
                </label>
                <label class="rb-field">
                    <span class="rb-label">{{ say('inspect.rows') }}</span>
                    <select
                        :value="spec.options?.limit ?? 100"
                        @change="
                            change({
                                options: {
                                    ...spec.options,
                                    limit: Number(($event.target as HTMLSelectElement).value),
                                },
                            })
                        "
                    >
                        <option v-for="count in rowCounts" :key="count" :value="count">
                            {{ count }}
                        </option>
                    </select>
                </label>
            </div>
        </template>

        <label v-if="(lead || feed) && !alone" class="rb-block rb-field">
            <span class="rb-label">{{ say('inspect.name') }}</span>
            <input
                type="text"
                maxlength="120"
                :value="spec.title ?? ''"
                :placeholder="say('inspect.name_hint')"
                data-testid="widget-title"
                @change="
                    change({ title: ($event.target as HTMLInputElement).value.trim() || null })
                "
            />
        </label>

        <div class="rb-block">
            <p class="rb-label">{{ say('inspect.position') }}</p>
            <StepControl
                v-if="!phone"
                :name="say('inspect.column')"
                :value="widget.x + 1"
                :less="what('column', false)"
                :greater="what('column', true)"
                :signs="['←', '→']"
                :can-less="room.left"
                :can-more="room.right"
                testid="column"
                @less="emit('place', { x: widget.x - 1 })"
                @more="emit('place', { x: widget.x + 1 })"
            />
            <StepControl
                v-if="!phone"
                :name="say('inspect.row')"
                :value="widget.y + 1"
                :less="what('row', false)"
                :greater="what('row', true)"
                :signs="['↑', '↓']"
                :can-less="upOk"
                :can-more="downOk"
                testid="row"
                @less="emit('step', -1)"
                @more="emit('step', 1)"
            />
            <StepControl
                :name="say('inspect.width')"
                :value="widget.w"
                :less="what('width', false)"
                :greater="what('width', true)"
                :can-less="room.narrower"
                :can-more="room.wider"
                testid="width"
                @less="emit('place', { w: widget.w - 1 })"
                @more="emit('place', { w: widget.w + 1 })"
            />
            <StepControl
                :name="say('inspect.height')"
                :value="widget.h"
                :less="what('height', false)"
                :greater="what('height', true)"
                :can-less="room.lower"
                :can-more="room.taller"
                testid="height"
                @less="emit('place', { h: widget.h - 1 })"
                @more="emit('place', { h: widget.h + 1 })"
            />
            <p v-if="!phone" class="rb-hint">{{ say('inspect.position_note') }}</p>
        </div>

        <button type="button" class="rb-remove" data-testid="widget-remove" @click="emit('remove')">
            <span aria-hidden="true">🗑</span> {{ say('inspect.remove') }}
        </button>
    </div>
</template>
