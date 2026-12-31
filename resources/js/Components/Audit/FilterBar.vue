<script setup lang="ts">
// Doc 17 FR-08: the questions the log can be asked. Every change goes out at once; the page
// keeps them in its address, so that a link shows the same entries.
import { computed, ref } from 'vue';
import PersonPicker from './PersonPicker.vue';
import PopPicker from './PopPicker.vue';
import { copy, type Copy, type Filters } from './audit';
import { shiftDay } from './auditTime';

export type Module = { key: string; label: string; actions: { key: string; label: string }[] };

const props = defineProps<{
    modelValue: Filters;
    t: Copy;
    modules: Module[];
    objectTypes: Record<string, string>;
    today: string;
}>();
const emit = defineEmits<{ 'update:modelValue': [filters: Filters] }>();
const l = copy(props.t, 'log');
const a = copy(props.t, 'actor');

function set(change: Filters): void {
    const next = { ...props.modelValue, ...change };
    for (const key of Object.keys(next) as (keyof Filters)[]) {
        const value = next[key];
        if (value === undefined || value === '' || (Array.isArray(value) && value.length === 0))
            delete next[key];
    }
    emit('update:modelValue', next);
}
function put(key: keyof Filters, event: Event): void {
    set({ [key]: (event.target as HTMLInputElement | HTMLSelectElement).value.trim() });
}

// ── the period ──
const quarterStart = computed(() => {
    const [year, month] = props.today.split('-').map(Number) as [number, number];
    return `${year}-${String(Math.floor((month - 1) / 3) * 3 + 1).padStart(2, '0')}-01`;
});
const periods = computed<Record<string, Filters>>(() => ({
    any_time: { from: undefined, to: undefined },
    today: { from: props.today, to: undefined },
    days_7: { from: shiftDay(props.today, -6), to: undefined },
    days_30: { from: shiftDay(props.today, -29), to: undefined },
    quarter: { from: quarterStart.value, to: undefined },
}));
const custom = ref(false);
const period = computed(() => {
    if (custom.value) return 'custom';
    const { from, to } = props.modelValue;
    return (
        Object.entries(periods.value).find(([, p]) => p.from === from && p.to === to)?.[0] ??
        'custom'
    );
});
function choosePeriod(event: Event): void {
    const key = (event.target as HTMLSelectElement).value;
    custom.value = key === 'custom';
    if (!custom.value) set(periods.value[key] ?? {});
}

// ── the action ──
const search = ref('');
const shown = computed(() => {
    const q = search.value.trim().toLowerCase();
    return props.modules
        .map((m) => ({
            ...m,
            actions: m.actions.filter(
                (x) =>
                    q === '' ||
                    x.label.toLowerCase().includes(q) ||
                    x.key.includes(q) ||
                    m.label.toLowerCase().includes(q),
            ),
        }))
        .filter((m) => m.actions.length > 0);
});
const actionLabel = computed(() => {
    const { module, actions } = props.modelValue;
    if (actions?.length === 1)
        return (
            props.modules.flatMap((m) => m.actions).find((x) => x.key === actions[0])?.label ??
            actions[0]!
        );
    if (actions) return l('actions_chosen', { count: actions.length });
    if (module)
        return l('whole_module', {
            module: props.modules.find((m) => m.key === module)?.label ?? module,
        });
    return l('any_action');
});
function toggleAction(key: string): void {
    const now = props.modelValue.actions ?? [];
    set({
        module: undefined,
        actions: now.includes(key) ? now.filter((k) => k !== key) : [...now, key],
    });
}
function toggleModule(key: string): void {
    set({ actions: undefined, module: props.modelValue.module === key ? undefined : key });
}

// ── the rest ──
const FURTHER: (keyof Filters)[] = [
    'actor_type',
    'object_type',
    'object',
    'ip',
    'has_reason',
    'trace',
];
const more = ref(FURTHER.some((key) => props.modelValue[key] !== undefined));
const any = computed(() => Object.keys(props.modelValue).length > 0);
</script>

<template>
    <div
        role="search"
        class="au-card au-filters"
        :aria-label="l('filters')"
        data-testid="audit-filters"
    >
        <label class="au-field">
            <span>{{ l('period') }}</span>
            <select :value="period" data-testid="filter-period" @change="choosePeriod">
                <option v-for="(_, key) in periods" :key="key" :value="key">{{ l(key) }}</option>
                <option value="custom">{{ l('custom') }}</option>
            </select>
        </label>
        <template v-if="period === 'custom'">
            <label class="au-field">
                <span>{{ l('from') }}</span>
                <input
                    type="date"
                    :value="modelValue.from"
                    :max="modelValue.to ?? today"
                    :title="l('utc_days')"
                    data-testid="filter-from"
                    @change="put('from', $event)"
                />
            </label>
            <label class="au-field">
                <span>{{ l('to') }}</span>
                <input
                    type="date"
                    :value="modelValue.to"
                    :min="modelValue.from"
                    :max="today"
                    :title="l('utc_days')"
                    data-testid="filter-to"
                    @change="put('to', $event)"
                />
            </label>
        </template>

        <PopPicker
            :label="l('action')"
            :value="actionLabel"
            :chosen="!!(modelValue.actions || modelValue.module)"
            testid="action-picker"
        >
            <input
                v-model="search"
                type="search"
                class="bo-in"
                :placeholder="l('search_actions')"
                :aria-label="l('search_actions')"
                data-testid="action-search"
            />
            <section v-for="module in shown" :key="module.key">
                <h4>{{ module.label }}</h4>
                <ul>
                    <li>
                        <label>
                            <input
                                type="checkbox"
                                :checked="modelValue.module === module.key"
                                @change="toggleModule(module.key)"
                            />
                            <i>{{ l('whole_module', { module: module.label }) }}</i>
                        </label>
                    </li>
                    <li v-for="action in module.actions" :key="action.key">
                        <label>
                            <input
                                type="checkbox"
                                :checked="modelValue.actions?.includes(action.key)"
                                :data-action="action.key"
                                @change="toggleAction(action.key)"
                            />
                            {{ action.label }}
                        </label>
                    </li>
                </ul>
            </section>
            <p v-if="shown.length === 0" class="au-muted">{{ l('no_actions', { q: search }) }}</p>
        </PopPicker>

        <PersonPicker
            :model-value="modelValue.actor"
            :t="t"
            :label="l('who')"
            :empty="l('anyone')"
            @update:model-value="set({ actor: $event })"
        />

        <label class="au-field">
            <span>{{ l('visibility') }}</span>
            <select
                :value="modelValue.visibility ?? ''"
                data-testid="filter-visibility"
                @change="put('visibility', $event)"
            >
                <option value="">{{ l('any') }}</option>
                <option value="high">{{ l('only_high') }}</option>
                <option value="standard">{{ l('only_standard') }}</option>
            </select>
        </label>

        <template v-if="more">
            <label class="au-field">
                <span>{{ l('object_type') }}</span>
                <select
                    :value="modelValue.object_type ?? ''"
                    data-testid="filter-object-type"
                    @change="put('object_type', $event)"
                >
                    <option value="">{{ l('any') }}</option>
                    <option v-for="(label, key) in objectTypes" :key="key" :value="key">
                        {{ label }}
                    </option>
                </select>
            </label>
            <label class="au-field">
                <span>{{ l('object') }}</span>
                <input
                    type="text"
                    :value="modelValue.object"
                    :placeholder="l('object_hint')"
                    data-testid="filter-object"
                    @change="put('object', $event)"
                />
            </label>
            <label class="au-field">
                <span>{{ l('actor_type') }}</span>
                <select
                    :value="modelValue.actor_type ?? ''"
                    data-testid="filter-actor-type"
                    @change="put('actor_type', $event)"
                >
                    <option value="">{{ l('any') }}</option>
                    <option
                        v-for="type in [
                            'staff',
                            'system',
                            'ai',
                            'api_key',
                            'customer',
                            'platform_admin',
                        ]"
                        :key="type"
                        :value="type"
                    >
                        {{ a(type) }}
                    </option>
                </select>
            </label>
            <label class="au-field">
                <span>{{ l('has_reason') }}</span>
                <select
                    :value="
                        modelValue.has_reason === undefined ? '' : modelValue.has_reason ? '1' : '0'
                    "
                    data-testid="filter-reason"
                    @change="
                        set({
                            has_reason: { '1': true, '0': false }[
                                ($event.target as HTMLSelectElement).value
                            ],
                        })
                    "
                >
                    <option value="">{{ l('any') }}</option>
                    <option value="1">{{ l('yes') }}</option>
                    <option value="0">{{ l('no') }}</option>
                </select>
            </label>
            <label class="au-field">
                <span>{{ l('ip') }}</span>
                <input
                    type="text"
                    size="16"
                    :value="modelValue.ip"
                    data-testid="filter-ip"
                    @change="put('ip', $event)"
                />
            </label>
            <label class="au-field">
                <span>{{ l('trace') }}</span>
                <input
                    type="text"
                    size="20"
                    :value="modelValue.trace"
                    data-testid="filter-trace"
                    @change="put('trace', $event)"
                />
            </label>
        </template>

        <button
            type="button"
            class="bo-link"
            :aria-expanded="more"
            data-testid="more-filters"
            @click="more = !more"
        >
            {{ more ? l('fewer_filters') : l('more_filters') }}
        </button>
        <button
            v-if="any"
            type="button"
            class="bo-link"
            data-testid="clear-filters"
            @click="((custom = false), emit('update:modelValue', {}))"
        >
            {{ l('clear') }}
        </button>
    </div>
</template>
