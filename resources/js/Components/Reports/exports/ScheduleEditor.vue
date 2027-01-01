<script setup lang="ts">
// B5-I07, I09, I13: the schedule editor. It says whose eyes the numbers are computed for, and because saving sends data to
// other people from then on, it asks once more, in nouns: who, what, when.
import { computed, nextTick, ref, useId } from 'vue';
import { DoorError, knock } from '../shell/doors';
import { useDialog } from '../shell/useDialog';
import { readAsk, type Ask, type Chosen, type Compare } from '../shell/ask';
import type { Say } from '../shell/words';
import ValueChoice from '../filters/ValueChoice.vue';
import FormatChoice from './FormatChoice.vue';
import RecipientPicker from './RecipientPicker.vue';
import { yourTime, type Format, type Recipient, type Schedule } from './exports';

type Draft = { target: { kind: string; key: string }; ask: Ask; chosen: Chosen[] };
type TargetChoice = { kind: string; key: string; title: string };

const props = defineProps<{
    schedule: Schedule | null;
    draft: Draft | null;
    targets: TargetChoice[];
    zone: string;
    offset: string;
    scope: string;
    presets: string[];
    dimensions: string[];
    ownDimensions: Record<string, string[]>;
    say: Say;
    pageSay: Say;
}>();
const emit = defineEmits<{ close: []; saved: [answer: { id: string; schedules: Schedule[] }] }>();

const id = useId();
const box = ref<HTMLElement | null>(null);
const open = ref(true);
const checking = ref(false);
useDialog(open, box, () => (checking.value ? back() : emit('close')));

const from = props.schedule ?? props.draft;
const key = (one: { kind: string; key: string } | null | undefined): string =>
    one ? `${one.kind}:${one.key}` : '';
const name = ref(props.schedule?.name ?? '');
const target = ref(
    props.targets.some((one) => key(one) === key(from?.target)) ? key(from?.target) : '',
);
const start = readAsk({
    preset: 'last_7_days',
    from: '',
    to: '',
    compare: 'none',
    ...(from?.ask ?? {}),
} as Ask);
const preset = ref(props.presets.includes(start.preset) ? start.preset : 'last_7_days');
const compare = ref<Compare>(start.compare);
const chosen = ref<Chosen[]>((from?.chosen ?? []).map((one) => ({ deleted: false, ...one })));
const cadence = ref<Schedule['cadence']>(props.schedule?.cadence ?? 'weekly');
const day = ref(props.schedule?.day ?? 1);
const time = ref(props.schedule?.time ?? '08:00');
const format = ref<Format>(props.schedule?.format ?? 'pdf');
const recipients = ref<Recipient[]>(props.schedule?.recipients ?? []);
const adding = ref('');
const wrong = ref<{ field: string; text: string } | null>(null);
const saving = ref(false);

const groups = computed(() =>
    (['report', 'dashboard'] as const)
        .map((kind) => ({
            kind,
            label: props.say(kind === 'report' ? 'editor.reports' : 'editor.dashboards'),
            list: props.targets.filter((one) => one.kind === kind),
        }))
        .filter((group) => group.list.length > 0),
);
const family = computed(() => (target.value.startsWith('report:') ? target.value.slice(7) : ''));
const dimensions = computed(() => [
    ...props.dimensions,
    ...(props.ownDimensions[family.value] ?? []),
]);
const dimName = (dimension: string): string =>
    props.pageSay(`filter.dim_family.${family.value}.${dimension}`) ||
    props.pageSay('filter.dim.' + dimension);
const chips = computed(() => {
    const out = new Map<string, Chosen[]>();
    for (const one of chosen.value)
        out.set(one.dimension, [...(out.get(one.dimension) ?? []), one]);
    return [...out];
});
const chipText = (dimension: string, values: Chosen[]): string =>
    `${dimName(dimension)}: ${values.map((one) => one.label).join(', ')}`;
const seesLess = computed(() => recipients.value.filter((one) => one.sees));
const moment = computed(() => `${time.value} ${props.zone}`);
const mine = computed(() =>
    yourTime(`${new Date().toISOString().slice(0, 10)}T${time.value}:00${props.offset}`, props.say),
);

function pickCadence(event: Event): void {
    cadence.value = (event.target as HTMLSelectElement).value as Schedule['cadence'];
    day.value = 1;
}
function apply(values: Chosen[]): void {
    chosen.value = [...chosen.value.filter((one) => one.dimension !== adding.value), ...values];
    adding.value = '';
}

const FIELDS = ['name', 'target', 'time', 'day', 'recipients'] as const;
function check(): void {
    wrong.value =
        name.value.trim() === ''
            ? { field: 'name', text: props.say('schedule.refused.name') }
            : target.value === ''
              ? { field: 'target', text: props.say('schedule.refused.target') }
              : !/^\d\d:\d\d$/.test(time.value)
                ? { field: 'time', text: props.say('schedule.refused.time') }
                : recipients.value.length === 0
                  ? { field: 'recipients', text: props.say('schedule.refused.recipients_none') }
                  : null;
    if (wrong.value !== null) {
        void show(wrong.value.field);
        return;
    }
    checking.value = true;
    void nextTick(() => box.value?.querySelector<HTMLElement>('[data-confirm]')?.focus());
}
async function show(field: string): Promise<void> {
    await nextTick();
    if ((FIELDS as readonly string[]).includes(field))
        box.value
            ?.querySelector<HTMLElement>(
                `[data-field="${field}"] input, [data-field="${field}"] select`,
            )
            ?.focus();
}
function back(): void {
    checking.value = false;
    void nextTick(() => box.value?.querySelector<HTMLElement>('[data-save]')?.focus());
}

const people = computed(() => {
    const names = recipients.value.map((one) => one.name);
    const last = names.pop() ?? '';
    return names.length === 0 ? last : `${names.join(', ')} ${props.say('confirm.and')} ${last}`;
});
const question = computed(() =>
    props.say('confirm.' + cadence.value, {
        count:
            recipients.value.length === 1
                ? props.say('schedule.recipient')
                : props.say('schedule.recipients', { count: recipients.value.length }),
        day: cadence.value === 'weekly' ? props.say('weekday.' + day.value) : day.value,
    }),
);

async function save(): Promise<void> {
    if (saving.value) return;
    saving.value = true;
    wrong.value = null;
    const [kind, ...rest] = target.value.split(':');
    const filters: Record<string, string[]> = {};
    for (const one of chosen.value) (filters[one.dimension] ??= []).push(one.id);
    const body = {
        name: name.value.trim(),
        target: { kind, key: rest.join(':') },
        ask: { preset: preset.value, compare: compare.value, filters },
        format: format.value,
        cadence: cadence.value,
        time: time.value,
        day: cadence.value === 'daily' ? null : day.value,
        recipients: {
            users: recipients.value.filter((one) => one.kind === 'user').map((one) => one.id),
            roles: recipients.value.filter((one) => one.kind === 'role').map((one) => one.id),
        },
    };
    try {
        emit(
            'saved',
            await knock<{ id: string; schedules: Schedule[] }>(
                '/reports/schedules' + (props.schedule ? '/' + props.schedule.id : ''),
                { method: props.schedule ? 'PUT' : 'POST', body },
            ),
        );
    } catch (error) {
        checking.value = false;
        wrong.value = {
            field: '',
            text:
                error instanceof DoorError && error.message !== ''
                    ? error.message
                    : props.say('editor.failed'),
        };
    }
    saving.value = false;
}
</script>

<template>
    <Teleport to="body">
        <div class="rp-veil rx-veil">
            <div
                ref="box"
                class="rx-box rx-editor"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="id"
                tabindex="-1"
                data-testid="schedule-editor"
            >
                <template v-if="checking">
                    <div class="rx-body rx-confirm" data-testid="schedule-confirm">
                        <div>
                            <span class="rx-badge bad"
                                ><span aria-hidden="true">▲</span> {{ say('confirm.badge') }}</span
                            >
                        </div>
                        <h2 :id="id" class="rx-title">{{ question }}</h2>
                        <p>
                            {{
                                say('confirm.text', {
                                    names: people,
                                    report: name.trim(),
                                    time: moment,
                                })
                            }}
                        </p>
                        <div class="rx-freeze">
                            <p>{{ say('confirm.freeze', { scope }) }}</p>
                            <p v-for="one in seesLess" :key="one.id">
                                {{
                                    say('editor.freeze_sees', {
                                        name: one.name,
                                        reach: one.sees ?? '',
                                    })
                                }}
                            </p>
                        </div>
                        <div class="rx-two">
                            <button type="button" class="rp-btn" :disabled="saving" @click="back">
                                {{ say('confirm.back') }}
                            </button>
                            <button
                                type="button"
                                class="rp-btn p"
                                data-confirm
                                :disabled="saving"
                                data-testid="schedule-yes"
                                @click="save"
                            >
                                {{ say(saving ? 'editor.saving' : 'confirm.yes') }}
                            </button>
                        </div>
                    </div>
                </template>
                <template v-else>
                    <header class="rx-head">
                        <div>
                            <h2 :id="id" class="rx-title">
                                {{ name.trim() || say(schedule ? 'editor.edit' : 'editor.new') }}
                            </h2>
                            <p class="rx-sub">{{ say('editor.sub') }}</p>
                        </div>
                        <button
                            type="button"
                            class="rp-x"
                            :aria-label="say('editor.close')"
                            @click="emit('close')"
                        >
                            <span aria-hidden="true">✕</span>
                        </button>
                    </header>
                    <form class="rx-body" novalidate @submit.prevent="check">
                        <p v-if="wrong" class="rx-wrong" role="alert" data-testid="schedule-wrong">
                            {{ wrong.text }}
                        </p>
                        <label class="rx-field" data-field="name">
                            <span>{{ say('editor.name') }}</span>
                            <input
                                v-model="name"
                                class="rp-in"
                                type="text"
                                maxlength="120"
                                autocomplete="off"
                                :placeholder="say('editor.name_hint')"
                                :aria-invalid="wrong?.field === 'name' ? 'true' : undefined"
                                data-autofocus
                                data-testid="schedule-name"
                            />
                        </label>
                        <label class="rx-field" data-field="target">
                            <span>{{ say('editor.send') }}</span>
                            <select
                                v-model="target"
                                class="rp-in"
                                :aria-invalid="wrong?.field === 'target' ? 'true' : undefined"
                                data-testid="schedule-target"
                            >
                                <option value="" disabled>
                                    {{ say('editor.send_choose') }}
                                </option>
                                <optgroup
                                    v-for="group in groups"
                                    :key="group.kind"
                                    :label="group.label"
                                >
                                    <option
                                        v-for="one in group.list"
                                        :key="key(one)"
                                        :value="key(one)"
                                    >
                                        {{ one.title }}
                                    </option>
                                </optgroup>
                            </select>
                        </label>
                        <div class="rx-pair">
                            <label class="rx-field">
                                <span>{{ say('editor.range') }}</span>
                                <select v-model="preset" class="rp-in" data-testid="schedule-range">
                                    <option v-for="one in presets" :key="one" :value="one">
                                        {{ pageSay('range.' + one) }}
                                    </option>
                                </select>
                            </label>
                            <label class="rx-field">
                                <span>{{ say('editor.compare') }}</span>
                                <select v-model="compare" class="rp-in">
                                    <option
                                        v-for="one in ['none', 'previous', 'year']"
                                        :key="one"
                                        :value="one"
                                    >
                                        {{ pageSay('compare.' + one) }}
                                    </option>
                                </select>
                            </label>
                        </div>
                        <div class="rx-field" role="group" :aria-label="say('editor.filters')">
                            <span>{{ say('editor.filters') }}</span>
                            <div class="rx-filter-line">
                                <span
                                    v-for="[dimension, values] in chips"
                                    :key="dimension"
                                    class="rx-tag"
                                >
                                    {{ chipText(dimension, values) }}
                                    <button
                                        type="button"
                                        :aria-label="
                                            say('editor.remove_filter', {
                                                name: dimName(dimension),
                                            })
                                        "
                                        @click="
                                            chosen = chosen.filter(
                                                (one) => one.dimension !== dimension,
                                            )
                                        "
                                    >
                                        <span aria-hidden="true">✕</span>
                                    </button>
                                </span>
                                <select
                                    v-model="adding"
                                    class="rp-in rx-add"
                                    :aria-label="say('editor.add_filter')"
                                    data-testid="schedule-add-filter"
                                >
                                    <option value="">{{ say('editor.add_filter') }}</option>
                                    <option v-for="one in dimensions" :key="one" :value="one">
                                        {{ dimName(one) }}
                                    </option>
                                </select>
                            </div>
                        </div>
                    </form>
                    <!-- Outside the form above: the choice of values is a form of its own. -->
                    <div v-if="adding" class="rx-body rx-values">
                        <ValueChoice
                            :key="adding"
                            :dimension="adding"
                            :name="dimName(adding)"
                            :chosen="chosen.filter((one) => one.dimension === adding)"
                            :say="pageSay"
                            @apply="apply"
                        />
                    </div>
                    <div class="rx-body rx-rest">
                        <div class="rx-pair three">
                            <label class="rx-field">
                                <span>{{ say('editor.every') }}</span>
                                <select
                                    :value="cadence"
                                    class="rp-in"
                                    data-testid="schedule-cadence"
                                    @change="pickCadence"
                                >
                                    <option
                                        v-for="one in ['daily', 'weekly', 'monthly']"
                                        :key="one"
                                        :value="one"
                                    >
                                        {{ say('editor.cadence.' + one) }}
                                    </option>
                                </select>
                            </label>
                            <label v-if="cadence !== 'daily'" class="rx-field" data-field="day">
                                <span>{{
                                    say(
                                        cadence === 'weekly'
                                            ? 'editor.on_weekday'
                                            : 'editor.on_day',
                                    )
                                }}</span>
                                <select
                                    v-model.number="day"
                                    class="rp-in"
                                    data-testid="schedule-day"
                                >
                                    <option
                                        v-for="n in cadence === 'weekly' ? 7 : 31"
                                        :key="n"
                                        :value="n"
                                    >
                                        {{ cadence === 'weekly' ? say('weekday.' + n) : n }}
                                    </option>
                                </select>
                            </label>
                            <label class="rx-field" data-field="time">
                                <span>{{ say('editor.at') }} ({{ zone }})</span>
                                <input
                                    v-model="time"
                                    type="time"
                                    class="rp-in"
                                    required
                                    :aria-invalid="wrong?.field === 'time' ? 'true' : undefined"
                                    data-testid="schedule-time"
                                />
                            </label>
                        </div>
                        <p v-if="cadence === 'monthly' && day > 28" class="rx-note">
                            {{ say('editor.day_last') }}
                        </p>
                        <div class="rx-field">
                            <span>{{ say('editor.format') }}</span>
                            <FormatChoice
                                v-model="format"
                                :say="say"
                                :label="say('editor.format')"
                            />
                        </div>
                        <div class="rx-field" data-field="recipients">
                            <span>{{ say('editor.recipients') }}</span>
                            <RecipientPicker
                                v-model="recipients"
                                :say="say"
                                :wrong="wrong?.field === 'recipients' ? wrong.text : undefined"
                            />
                        </div>
                        <div class="rx-freeze" data-testid="schedule-freeze">
                            <h3>{{ say('editor.freeze_title') }}</h3>
                            <p>{{ say('editor.freeze', { scope }) }}</p>
                            <p v-for="one in seesLess" :key="one.id">
                                {{
                                    say('editor.freeze_sees', {
                                        name: one.name,
                                        reach: one.sees ?? '',
                                    })
                                }}
                            </p>
                            <p v-if="schedule && !schedule.mine">
                                {{ say('editor.freeze_owner', { name: schedule.owner }) }}
                            </p>
                        </div>
                        <p class="rx-note">
                            {{ say('editor.zone', { zone }) }}
                            <template v-if="mine"
                                ><span data-testid="schedule-your-time">{{ mine }}</span
                                >.
                            </template>
                            {{ say('editor.mail') }}
                        </p>
                    </div>
                    <footer class="rx-foot">
                        <button type="button" class="rp-btn" @click="emit('close')">
                            {{ say('editor.cancel') }}
                        </button>
                        <button
                            type="button"
                            class="rp-btn p"
                            data-save
                            data-testid="schedule-save"
                            @click="check"
                        >
                            {{ say('editor.save') }}
                        </button>
                    </footer>
                </template>
            </div>
        </div>
    </Teleport>
</template>
