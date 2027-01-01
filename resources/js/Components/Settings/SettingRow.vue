<script setup lang="ts">
// B6-S11 J03: every key of the product is this one row: label, dotted name, description, a control
// that fits the value, who changed it and when, and the way back to the default. The server sends
// what the registry says about the key; nothing here knows any key by name.
import { computed } from 'vue';
import { text, type Texts } from './screens';

export interface Row {
    key: string;
    label: string;
    help: string;
    control: string;
    unit: string | null;
    min: number | null;
    max: number | null;
    choices: { value: string; label: string }[] | null;
    value: unknown;
    said: string;
    default: unknown;
    default_said: string | null;
    modified: boolean;
    overridden: boolean;
    version: number | null;
    provenance: string | null;
    floor: string | null;
    editable: boolean;
    high_risk: boolean;
    typed: string | null;
    counts: boolean;
    note: string | null;
    is_new: boolean;
}
export interface Panel {
    title: string;
    lines: { tone: string; text: string }[];
}

const props = defineProps<{
    row: Row;
    copy: Texts;
    /** The value on the screen: the saved one, or what the person chose and did not save yet. */
    modelValue: unknown;
    changed: boolean;
    may: boolean;
    panel?: Panel | null;
    counted?: string;
    problem?: string;
    waiting?: string;
}>();
const emit = defineEmits<{ 'update:modelValue': [unknown]; reset: [] }>();

const t = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, key, vars);
const id = computed(() => 'set-' + props.row.key.replaceAll('.', '-'));
const live = computed(() => props.may && props.row.editable);
const set = (value: unknown): void => emit('update:modelValue', value);
const described = computed(() =>
    [id.value + '-help', props.problem ? id.value + '-bad' : ''].filter(Boolean).join(' '),
);

type Map = Record<string, unknown>;
const map = computed<Map>(() =>
    props.modelValue && typeof props.modelValue === 'object' ? (props.modelValue as Map) : {},
);
const list = computed<string[]>(() =>
    Array.isArray(props.modelValue) ? (props.modelValue as string[]) : [],
);
const part = (name: string, value: unknown): void => set({ ...map.value, [name]: value });
const flat = computed(
    () =>
        props.row.control === 'structure' &&
        !Array.isArray(props.modelValue) &&
        Object.keys(map.value).length > 0 &&
        Object.values(map.value).every((v) => typeof v === 'number'),
);
function toggleIn(value: string): void {
    set(
        list.value.includes(value) ? list.value.filter((v) => v !== value) : [...list.value, value],
    );
}
function number(raw: string): unknown {
    return raw.trim() !== '' && /^-?\d+$/.test(raw.trim()) ? Number(raw) : raw;
}
const words = (code: string): string => {
    const own = map.value[code];
    return Array.isArray(own) ? own.join(', ') : '';
};
const lines = (code: string): string => {
    const own = map.value[code];
    return Array.isArray(own) ? own.join('\n') : '';
};
interface Criterion {
    id: string;
    label: string;
    weight: unknown;
}
const criteria = computed(() =>
    Array.isArray(props.modelValue) ? (props.modelValue as Criterion[]) : [],
);
const criterion = (at: number, change: Partial<Criterion>): void =>
    set(criteria.value.map((c, i) => (i === at ? { ...c, ...change } : c)));
// The id never changes with the words, so a score of last month still belongs to its point.
const addCriterion = (): void =>
    set([
        ...criteria.value,
        { id: 'c_' + Math.random().toString(36).slice(2, 10), label: '', weight: 1 },
    ]);
const chosen = computed(
    () =>
        ['select', 'calendar', 'gateway'].includes(props.row.control) ||
        props.row.control.startsWith('reference:'),
);
</script>

<template>
    <div :id="row.key" class="row" :class="{ changed }" :data-testid="'setting-' + row.key">
        <div class="row-l">
            <div class="row-h">
                <span v-if="row.floor" aria-hidden="true">🔒</span>
                <component
                    :is="live ? 'label' : 'span'"
                    :for="live ? id : undefined"
                    class="row-n"
                    >{{ row.label }}</component
                >
                <span v-if="row.floor" class="set-chip">{{ row.floor }}</span>
                <span v-if="row.modified" class="set-chip warn" data-testid="modified">{{
                    t('modified')
                }}</span>
                <span v-if="row.is_new" class="set-chip ok">{{ t('new') }}</span>
            </div>
            <code>{{ row.key }}</code>
            <p :id="id + '-help'" class="set-help">{{ row.help }}</p>
            <p v-if="row.note" class="set-muted">{{ row.note }}</p>
            <p v-if="row.provenance" class="set-muted" data-testid="provenance">
                {{ row.provenance
                }}<template v-if="row.default_said !== null">
                    · {{ t('default', { value: row.default_said }) }}</template
                >
                <button
                    v-if="live && row.overridden"
                    type="button"
                    class="set-link"
                    data-testid="reset"
                    @click="emit('reset')"
                >
                    {{ t('reset') }}
                </button>
            </p>
        </div>

        <div class="row-c">
            <template v-if="row.control === 'stop_page'">
                <b>{{ row.said }}</b>
                <a class="set-link" href="/admin/settings/stops">{{ t('to_stops') }}</a>
            </template>
            <b v-else-if="!live || (row.control === 'structure' && !flat)" class="row-v">{{
                row.said
            }}</b>

            <button
                v-else-if="row.control === 'toggle'"
                :id="id"
                type="button"
                role="switch"
                class="sw"
                :aria-checked="modelValue === true"
                :aria-label="row.label"
                :aria-describedby="described"
                @click="set(modelValue !== true)"
            >
                <span class="sw-k" aria-hidden="true" />
                <span class="sw-t">{{ modelValue === true ? t('on') : t('off') }}</span>
            </button>

            <div
                v-else-if="row.control === 'segments'"
                class="seg"
                role="radiogroup"
                :aria-label="row.label"
                :aria-describedby="described"
            >
                <label
                    v-for="c in row.choices"
                    :key="c.value"
                    :class="{ on: modelValue === c.value }"
                >
                    <input
                        type="radio"
                        :name="id"
                        :value="c.value"
                        :checked="modelValue === c.value"
                        @change="set(c.value)"
                    />{{ c.label }}
                </label>
            </div>

            <select
                v-else-if="chosen"
                :id="id"
                class="set-in"
                :value="modelValue ?? ''"
                :aria-invalid="!!problem"
                :aria-describedby="described"
                @change="set(($event.target as HTMLSelectElement).value)"
            >
                <option v-for="c in row.choices" :key="c.value" :value="c.value">
                    {{ c.label }}
                </option>
            </select>

            <span v-else-if="row.control === 'number'" class="row-num">
                <input
                    :id="id"
                    class="set-in num"
                    inputmode="numeric"
                    autocomplete="off"
                    :value="modelValue"
                    :aria-invalid="!!problem"
                    :aria-describedby="described"
                    @input="set(number(($event.target as HTMLInputElement).value))"
                />
                <span v-if="row.unit">{{ row.unit }}</span>
            </span>

            <span v-else-if="row.control === 'secret'" class="row-num">
                <input
                    :id="id"
                    class="set-in"
                    type="password"
                    autocomplete="new-password"
                    :placeholder="t('secret_new')"
                    :value="modelValue ?? ''"
                    :aria-describedby="described"
                    @input="set(($event.target as HTMLInputElement).value)"
                />
                <span class="set-muted">{{ row.said }}</span>
            </span>

            <fieldset v-else-if="row.control === 'roles'" class="ticks">
                <legend class="sr">{{ row.label }}</legend>
                <label v-for="c in row.choices" :key="c.value">
                    <input
                        type="checkbox"
                        :checked="list.includes(c.value)"
                        @change="toggleIn(c.value)"
                    />{{ c.label }}
                </label>
            </fieldset>

            <span v-else-if="row.control === 'time_range'" class="row-num">
                <label
                    >{{ t('from') }}
                    <input
                        :id="id"
                        class="set-in"
                        type="time"
                        :value="map.start"
                        @input="part('start', ($event.target as HTMLInputElement).value)"
                /></label>
                <label
                    >{{ t('until') }}
                    <input
                        class="set-in"
                        type="time"
                        :value="map.end"
                        @input="part('end', ($event.target as HTMLInputElement).value)"
                /></label>
            </span>

            <span v-else-if="row.control === 'money'" class="row-num">
                <input
                    :id="id"
                    class="set-in num"
                    inputmode="numeric"
                    :aria-label="t('amount')"
                    :value="map.amount"
                    @input="part('amount', number(($event.target as HTMLInputElement).value))"
                />
                <select
                    class="set-in"
                    :aria-label="t('amount_currency')"
                    :value="map.currency"
                    @change="part('currency', ($event.target as HTMLSelectElement).value)"
                >
                    <option v-for="c in row.choices" :key="c.value" :value="c.value">
                        {{ c.label }}
                    </option>
                </select>
            </span>

            <span v-else-if="row.control === 'words_per_language'" class="row-words">
                <label v-for="c in row.choices" :key="c.value"
                    >{{ c.label }}
                    <input
                        class="set-in"
                        :value="words(c.value)"
                        @change="
                            part(
                                c.value,
                                ($event.target as HTMLInputElement).value
                                    .split(/[,፣]/)
                                    .map((w) => w.trim())
                                    .filter(Boolean),
                            )
                        "
                /></label>
                <span class="set-muted">{{ t('words_hint') }}</span>
            </span>

            <span v-else-if="row.control === 'lines_per_language'" class="row-words">
                <label v-for="c in row.choices" :key="c.value"
                    >{{ c.label }}
                    <textarea
                        class="set-in"
                        rows="4"
                        :lang="c.value"
                        :value="lines(c.value)"
                        :aria-describedby="described"
                        @change="
                            part(
                                c.value,
                                ($event.target as HTMLTextAreaElement).value
                                    .split('\n')
                                    .map((w) => w.trim())
                                    .filter(Boolean),
                            )
                        "
                    ></textarea>
                </label>
                <span class="set-muted">{{ t('lines_hint') }}</span>
            </span>

            <span v-else-if="row.control === 'criteria'" class="row-words" data-testid="criteria">
                <span v-for="(c, i) in criteria" :key="c.id" class="crit">
                    <textarea
                        class="set-in"
                        rows="2"
                        maxlength="160"
                        :aria-label="t('criterion')"
                        :value="c.label"
                        @input="
                            criterion(i, { label: ($event.target as HTMLTextAreaElement).value })
                        "
                    ></textarea>
                    <input
                        class="set-in num"
                        inputmode="numeric"
                        :aria-label="t('weight')"
                        :value="c.weight"
                        @input="
                            criterion(i, {
                                weight: number(($event.target as HTMLInputElement).value),
                            })
                        "
                    />
                    <button
                        type="button"
                        class="set-link"
                        :aria-label="t('criterion_remove', { name: c.label })"
                        @click="set(criteria.filter((_, at) => at !== i))"
                    >
                        ✕
                    </button>
                </span>
                <button
                    type="button"
                    class="set-link"
                    data-testid="criterion-add"
                    @click="addCriterion"
                >
                    + {{ t('criterion_add') }}
                </button>
            </span>

            <span v-else-if="flat" class="row-words">
                <label v-for="(v, k) in map" :key="k"
                    >{{ k }}
                    <input
                        class="set-in num"
                        inputmode="numeric"
                        :value="v"
                        @input="part(String(k), number(($event.target as HTMLInputElement).value))"
                /></label>
            </span>

            <input
                v-else
                :id="id"
                class="set-in"
                autocomplete="off"
                :value="modelValue ?? ''"
                :aria-invalid="!!problem"
                :aria-describedby="described"
                @input="set(($event.target as HTMLInputElement).value)"
            />
        </div>

        <p
            v-if="problem"
            :id="id + '-bad'"
            class="set-bad row-w"
            role="alert"
            data-testid="problem"
        >
            ! {{ problem }}
        </p>
        <p v-if="waiting" class="set-note row-w" role="status">{{ waiting }}</p>
        <div
            v-if="panel && changed"
            class="set-note warn row-w panel"
            role="status"
            data-testid="consequence"
        >
            <b>{{ panel.title }}</b>
            <span class="panel-c">{{ counted }}</span>
            <ul>
                <li v-for="(line, i) in panel.lines" :key="i">
                    <span aria-hidden="true">{{
                        line.tone === 'ok' ? '✓' : line.tone === 'warn' ? '!' : '·'
                    }}</span>
                    {{ line.text }}
                </li>
            </ul>
        </div>
        <slot />
    </div>
</template>

<style>
.row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(200px, 300px);
    gap: 8px 24px;
    padding: 16px;
    border-block-start: 1px solid var(--ds-border-soft);
    scroll-margin-top: 16px;
}
.row:first-child {
    border-block-start: 0;
}
.row:target {
    background: var(--ds-row-hover);
}
.row.changed {
    box-shadow: inset 3px 0 0 var(--ds-accent);
}
.row p {
    margin: 0;
}
.row-l {
    display: grid;
    gap: 3px;
    align-content: start;
    min-width: 0;
}
.row-h {
    display: flex;
    gap: 8px;
    align-items: center;
    flex-wrap: wrap;
}
.row-n {
    font-weight: 600;
    font-size: 13.5px;
}
.row-c {
    display: grid;
    gap: 6px;
    align-content: start;
    justify-items: start;
}
.row-c > .set-in {
    width: 100%;
}
.row-v {
    overflow-wrap: anywhere;
}
.row-num {
    display: flex;
    gap: 8px;
    align-items: center;
    flex-wrap: wrap;
}
.set-in.num {
    width: 96px;
    text-align: end;
    font-variant-numeric: tabular-nums;
}
.row-words {
    display: grid;
    gap: 6px;
    width: 100%;
}
.row-words label {
    display: grid;
    gap: 3px;
    font-size: 12px;
}
.row-words > .set-link {
    justify-self: start;
}
.crit {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 48px 32px;
    gap: 6px;
    align-items: start;
}
.crit .set-in.num {
    width: 48px;
}
.crit .set-link {
    min-height: 32px;
}
.row-w {
    grid-column: 1 / -1;
}
.panel {
    display: block;
}
.panel-c {
    font-size: 11.5px;
    margin-inline-start: 8px;
}
.panel ul {
    margin: 6px 0 0;
    padding: 0;
    list-style: none;
    display: grid;
    gap: 3px;
}
.sr {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip-path: inset(50%);
}
.seg {
    display: inline-flex;
    border: 1px solid var(--ds-border-strong);
    border-radius: 8px;
    overflow: hidden;
    flex-wrap: wrap;
}
.seg label {
    padding: 7px 12px;
    font-size: 12.5px;
    cursor: pointer;
    border-inline-start: 1px solid var(--ds-border);
}
.seg label:first-child {
    border-inline-start: 0;
}
.seg label.on {
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
    font-weight: 600;
}
.seg label:focus-within {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: -2px;
}
.seg input {
    position: absolute;
    opacity: 0;
}
.ticks {
    display: grid;
    gap: 6px;
    border: 0;
    margin: 0;
    padding: 0;
}
.ticks label {
    display: flex;
    gap: 8px;
    align-items: center;
}
@media (max-width: 767px) {
    .row {
        grid-template-columns: 1fr;
        padding: 14px;
    }
}
</style>
