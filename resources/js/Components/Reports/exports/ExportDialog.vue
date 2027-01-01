<script setup lang="ts">
// B5-I01, I04, I13: the dialog shows what will be baked into the file before anybody commits to it — range, comparison,
// filters, whose numbers — and what will be left out: live figures, and what this person may not see. Below it the file is
// made while the page stays usable. Opened from a report page, a dashboard and the list behind a number.
import { computed, ref, toRef, useId, watch } from 'vue';
import { DoorError, knock, wasStopped } from '../shell/doors';
import { useDialog } from '../shell/useDialog';
import { sayer, type Copy } from '../shell/words';
import { askBody, askQuery, type Ask } from '../shell/ask';
import FormatChoice from './FormatChoice.vue';
import ProgressDrawer from './ProgressDrawer.vue';
import { useExports, type ExportItem, type Format, type Preview, type Target } from './exports';

const props = defineProps<{ target: Target; ask: Ask; copy: Copy; open: boolean }>();
const emit = defineEmits<{ close: []; started: [item: ExportItem] }>();

const say = sayer(props.copy);
const id = useId();
const box = ref<HTMLElement | null>(null);
useDialog(toRef(props, 'open'), box, () => emit('close'));

const format = ref<Format>(props.target.kind === 'list' ? 'xlsx' : 'pdf');
const language = ref<'en' | 'am'>(
    typeof document !== 'undefined' && document.documentElement.lang.startsWith('am') ? 'am' : 'en',
);
const preview = ref<Preview | null>(null);
const wrong = ref('');
const starting = ref(false);
const { list, lost, put } = useExports();
const mine = ref<string[]>([]);
const shown = computed(() => list.value.filter((one) => mine.value.includes(one.id)));

const leaveWord = computed(() => (shown.value.length === 0 ? 'dialog.cancel' : 'dialog.close'));

let stop: AbortController | null = null;
async function look(): Promise<void> {
    stop?.abort();
    stop = new AbortController();
    preview.value = null;
    wrong.value = '';
    const { kind, key } = props.target;
    const side = props.target.kind === 'list' ? (props.target.side ?? 'value') : 'value';
    try {
        preview.value = await knock<Preview>(
            '/reports/exports/preview?' + askQuery(props.ask, { kind, key, side }),
            { signal: stop.signal },
        );
    } catch (error) {
        if (!wasStopped(error)) wrong.value = words(error);
    }
}
watch(
    () => props.open,
    (is) => {
        if (!is) return;
        mine.value = [];
        void look();
    },
    { immediate: true },
);

const words = (error: unknown): string =>
    error instanceof DoorError && error.message !== '' ? error.message : say('dialog.failed');

const LEFT = { live: 'live', restricted: 'locked', needs_update: 'old' } as const;
const leftOut = computed(() =>
    (['live', 'restricted', 'needs_update'] as const)
        .map((reason) => ({
            reason,
            names:
                preview.value?.left_out
                    .filter((one) => one.reason === reason)
                    .map((one) => one.title) ?? [],
        }))
        .filter((group) => group.names.length > 0)
        .map(({ reason, names }) => ({
            reason,
            head: say(`dialog.${LEFT[reason]}_${names.length === 1 ? 'one' : 'many'}`, {
                count: names.length,
            }),
            text: say(`dialog.${LEFT[reason]}_text`, {
                names: names.map((name) => `“${name}”`).join(', '),
            }),
        })),
);

async function make(): Promise<void> {
    if (starting.value) return;
    starting.value = true;
    wrong.value = '';
    try {
        const { export: item } = await knock<{ export: ExportItem }>('/reports/exports', {
            method: 'POST',
            body: {
                target: props.target,
                format: format.value,
                language: language.value,
                ask: askBody(props.ask),
            },
        });
        mine.value = [item.id, ...mine.value];
        put(item);
        emit('started', item);
    } catch (error) {
        wrong.value = words(error);
    }
    starting.value = false;
}
async function again(item: ExportItem, withoutPeople: boolean): Promise<void> {
    starting.value = true;
    try {
        const { export: next } = await knock<{ export: ExportItem }>(
            `/reports/exports/${item.id}/retry`,
            {
                method: 'POST',
                body: { without_people: withoutPeople },
            },
        );
        mine.value = [next.id, ...mine.value.filter((one) => one !== item.id)];
        put(next);
    } catch (error) {
        wrong.value = words(error);
    }
    starting.value = false;
}
</script>

<template>
    <Teleport to="body">
        <div v-if="open" class="rp-veil rx-veil" @click.self="emit('close')">
            <div
                ref="box"
                class="rx-box"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="id"
                tabindex="-1"
                data-testid="export-dialog"
            >
                <header class="rx-head">
                    <div>
                        <h2 :id="id" class="rx-title">
                            {{ say('dialog.title', { name: preview?.title ?? '…' }) }}
                        </h2>
                        <p class="rx-sub">{{ say('dialog.sub') }}</p>
                    </div>
                    <button
                        type="button"
                        class="rp-x"
                        :aria-label="say('dialog.close')"
                        data-testid="export-close"
                        @click="emit('close')"
                    >
                        <span aria-hidden="true">✕</span>
                    </button>
                </header>
                <div class="rx-body">
                    <FormatChoice v-model="format" :say="say" :label="say('dialog.format')" />
                    <section class="rx-inside" :aria-busy="preview === null">
                        <h3>{{ say('dialog.inside') }}</h3>
                        <p v-if="preview === null" class="rx-note" role="status">
                            {{ wrong === '' ? say('dialog.loading') : '—' }}
                        </p>
                        <template v-else>
                            <ul class="rx-chips" data-testid="export-chips">
                                <li v-for="chip in preview.chips" :key="chip">{{ chip }}</li>
                                <li v-if="preview.business_hours">
                                    {{ say('dialog.business_hours') }}
                                </li>
                            </ul>
                            <p class="rx-note rx-scope">
                                {{ say('dialog.scope', { scope: preview.scope }) }}
                            </p>
                        </template>
                    </section>
                    <p
                        v-for="group in leftOut"
                        :key="group.reason"
                        class="rx-warn"
                        :data-testid="'export-left-' + group.reason"
                    >
                        <b>{{ group.head }}</b> {{ group.text }}
                    </p>
                    <p v-if="preview?.pdf_rows && format === 'pdf'" class="rx-warn">
                        {{ say('dialog.pdf_rows', { count: preview.pdf_rows }) }}
                    </p>
                    <fieldset class="rx-lang">
                        <legend>{{ say('dialog.language') }}</legend>
                        <label v-for="one in ['en', 'am'] as const" :key="one"
                            ><input
                                v-model="language"
                                type="radio"
                                :value="one"
                                :data-testid="'language-' + one"
                            />
                            {{ say('dialog.languages.' + one) }}</label
                        >
                    </fieldset>
                    <p class="rx-note">{{ say('dialog.watermark') }}</p>
                    <p v-if="wrong" class="rx-wrong" role="alert">
                        {{ wrong }}
                        <button v-if="preview === null" type="button" class="rp-link" @click="look">
                            {{ say('dialog.retry') }}
                        </button>
                    </p>
                    <ProgressDrawer
                        v-if="shown.length > 0"
                        :items="shown"
                        :lost="lost"
                        :busy="starting"
                        :say="say"
                        can-export
                        @retry="again"
                        @dismiss="(item) => (mine = mine.filter((one) => one !== item.id))"
                    />
                </div>
                <footer class="rx-foot">
                    <button type="button" class="rp-btn" @click="emit('close')">
                        {{ say(leaveWord) }}
                    </button>
                    <button
                        type="button"
                        class="rp-btn p"
                        :disabled="starting || preview === null"
                        data-testid="export-make"
                        @click="make"
                    >
                        {{
                            starting
                                ? say('dialog.making')
                                : say('dialog.make', {
                                      format: say('dialog.format_name.' + format),
                                  })
                        }}
                    </button>
                </footer>
            </div>
        </div>
    </Teleport>
</template>
