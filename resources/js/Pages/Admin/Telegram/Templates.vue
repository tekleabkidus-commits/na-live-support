<script setup lang="ts">
// B6-S05 — Bot messages & commands (FR-25/FR-28; rows E07–E11). The shipped wording always stands
// beside the company's own, and "reset" goes back to it. Three messages are off until the company
// publishes them (ADR 0080), and each one says whether it is sent, and when. Changes live on this page
// until Publish, which sends all of them at once; the server checks every rule again. The /language gate
// names what is missing (§14). Under 1024 px the page is read-only.
import { computed, nextTick, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useLanguageName } from '../../../Components/Backoffice/backofficeNav';
import BotPicker from '../../../Components/Telegram/BotPicker.vue';
import SendTestDialog from '../../../Components/Telegram/SendTestDialog.vue';
import TelegramDialog from '../../../Components/Telegram/TelegramDialog.vue';
import TelegramScreen from '../../../Components/Telegram/TelegramScreen.vue';
import {
    fill,
    useLeaveGuard,
    useWide,
    when,
    type BotChoice,
} from '../../../Components/Telegram/designer';
import { useTelegramAdmin } from '../../../Components/Telegram/telegramAdmin';

type Wording = {
    body: string | null;
    shipped: string | null;
    on: boolean; // false: nobody gets this message, and the shipped words are a proposal
    own: boolean; // the company's words are saved
    edited: boolean;
    by: string | null;
    at: string | null;
};

const props = defineProps<{
    bot: BotChoice | null;
    bots: BotChoice[];
    requiredKeys: string[];
    switchedKeys: string[];
    languages: string[]; // the ones this company works in (Doc 16 FR-07)
    templates: Record<string, Record<string, Wording>>;
    missing: Record<string, string[]>;
    menuInEnglish: number;
    commands: string[];
    variables: Record<string, number>;
    samples: Record<string, Record<string, string>>;
    maxLength: number;
    t: Record<string, string>;
    nav: Record<string, string>;
    shared: Record<string, string>;
    tabs: { key: string; href: string; label: string; active: boolean }[];
}>();

const languageName = useLanguageName();
const wide = useWide();
const readonly = computed(() => !wide.value);
const lang = ref('en');
const selectedKey = ref(props.requiredKeys[0] ?? 'greeting');
const edits = ref<Record<string, string>>({}); // "en.greeting" → the words typed here
const stopping = ref<string[]>([]); // switched messages that end with the next Publish
const publishing = ref(false);
const testing = ref(false);
const editor = ref<HTMLTextAreaElement | null>(null);
const { busy, notice, problem, send } = useTelegramAdmin(() => props.shared.failed ?? '');

const wording = (l: string, key: string): Wording | null => props.templates[l]?.[key] ?? null;
const current = computed(() => wording(lang.value, selectedKey.value));
const off = computed(() => current.value?.on === false);
const unwritten = computed(() => current.value?.body == null);
const stops = computed(() => stopping.value.includes(selectedKey.value));
/** The mode decides who sends two of them: the redirect belongs to Business mode, the greeting to the others (FR-05). */
const notFromThisBot = computed(() => {
    const business = props.bot?.mode === 'business';
    if (selectedKey.value === 'redirect' && !business) return props.t.only_business;
    return selectedKey.value === 'greeting' && business ? props.t.only_direct : undefined;
});
/** A message that somebody reads in the closed reply box is no chat message (FR-23). */
const forAgents = computed(() => selectedKey.value === 'window_guidance');
const shippedHere = computed(() => current.value?.shipped ?? null);
const text = computed({
    get: () => edits.value[`${lang.value}.${selectedKey.value}`] ?? current.value?.body ?? '',
    set: (words: string) => {
        edits.value[`${lang.value}.${selectedKey.value}`] = words;
    },
});

type Change = {
    language: string;
    key: string;
    body: string | null; // null: the company's words go, and the message is off
    seen: string | null;
    problem: ReturnType<typeof problemOf>;
};
const changes = computed(() =>
    props.languages.flatMap((language) =>
        props.requiredKeys.flatMap((key): Change[] => {
            const seen = wording(language, key)?.body ?? null;
            if (stopping.value.includes(key))
                return wording(language, key)?.own
                    ? [{ language, key, body: null, seen, problem: null }]
                    : [];
            const typed = edits.value[`${language}.${key}`]?.trim();
            return typed === undefined || typed === (seen ?? '')
                ? []
                : [{ language, key, body: typed, seen, problem: problemOf(key, typed) }];
        }),
    ),
);
/** Messages that are off today and go out from this Publish on. */
const turningOn = computed(() => [
    ...new Set(
        changes.value
            .filter((c) => c.body !== null && wording(c.language, c.key)?.on === false)
            .map((c) => c.key),
    ),
]);
const isChanged = (l: string, key: string): boolean =>
    changes.value.some((c) => c.language === l && c.key === key);
useLeaveGuard(computed(() => changes.value.length > 0));

/** The server's own rules, said while typing (TemplateEditor::check). */
function problemOf(key: string, words: string): 'variable' | 'dead_end' | 'long' | 'empty' | null {
    if (words.trim() === '') return 'empty';
    let length = [...words].length;
    for (const [whole, name] of words.matchAll(/\{\{([^]*?)(?:\}\}|$)/g)) {
        const max = whole.endsWith('}}') ? props.variables[(name ?? '').trim()] : undefined;
        if (max === undefined) return 'variable';
        length += max - [...whole].length;
    }
    if (length > props.maxLength) return 'long';
    if (key !== 'redirect') return null;
    const others = words.replace(
        new RegExp(
            `(?:https?://)?t\\.me/${props.bot?.username}\\b|@${props.bot?.username}\\b`,
            'gi',
        ),
        '',
    );
    return /\bt\.me\/\w{4,}|(?<![\w.])@[a-z]\w{3,31}\b|\bhttps?:\/\/\S+\.\S+/i.test(others)
        ? null
        : 'dead_end';
}
const trouble = computed(() =>
    unwritten.value && text.value === '' ? null : problemOf(selectedKey.value, text.value),
);
const preview = computed(() =>
    text.value.replace(
        /\{\{\s*(\w+)\s*\}\}/g,
        (whole, name: string) => props.samples[lang.value]?.[name] ?? whole,
    ),
);

async function insert(name: string): Promise<void> {
    const box = editor.value;
    const [from, to] = [
        box?.selectionStart ?? text.value.length,
        box?.selectionEnd ?? text.value.length,
    ];
    const words = `{{${name}}}`;
    text.value = text.value.slice(0, from) + words + text.value.slice(to);
    await nextTick();
    box?.focus();
    box?.setSelectionRange(from + words.length, from + words.length);
}
/** E08: the first name the bot does not know becomes the one it does. */
function useKnownName(): void {
    text.value = text.value.replace(/\{\{([^]*?)(?:\}\}|$)/g, (whole, name: string) =>
        whole.endsWith('}}') && name.trim() in props.variables ? whole : '{{first_name}}',
    );
}

const missingNames = (l: string): string =>
    (props.missing[l] ?? []).map((key) => props.t[`job_${key}`]).join(', ');
/** The languages in which this message is still missing, for its badge. */
const gapOf = (key: string): string | null =>
    props.languages.filter((l) => props.missing[l]?.includes(key))
        .map(languageName)
        .join(', ') || null;
const complete = (l: string): boolean => (props.missing[l] ?? []).length === 0;
const written = (l: string): number => props.requiredKeys.length - (props.missing[l] ?? []).length;
const firstGap = computed(() => {
    for (const language of props.languages) {
        const key = props.missing[language]?.[0];
        if (key) return { language, key };
    }
    return null;
});
async function openGap(): Promise<void> {
    if (!firstGap.value) return;
    lang.value = firstGap.value.language;
    selectedKey.value = firstGap.value.key;
    await nextTick();
    editor.value?.focus();
}

async function publish(): Promise<void> {
    const count = changes.value.length;
    const answer = await send('publish', 'POST', `bots/${props.bot?.id}/templates`, {
        changes: changes.value.map(({ language, key, body, seen }) => ({
            language,
            key,
            body,
            reset: body === null,
            seen,
        })),
    });
    if (!answer) return;
    publishing.value = false;
    notice.value = fill(props.t.published_notice, { count });
    router.reload({
        onSuccess: () => {
            edits.value = {};
            stopping.value = [];
        },
    });
}
function stop(): void {
    stopping.value.push(selectedKey.value);
}
function keepSending(): void {
    stopping.value = stopping.value.filter((key) => key !== selectedKey.value);
}
function openPublish(): void {
    problem.value = '';
    publishing.value = true;
}
function tested(sent: boolean): void {
    testing.value = false;
    notice.value = sent ? (props.shared.test_sent ?? '') : '';
}

const quiet = { borderColor: 'var(--ds-border-strong)', color: 'var(--ds-text-secondary)' };
const strong = { background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' };
const pane = { borderColor: 'var(--ds-border)', background: 'var(--ds-panel-bg)' };
const inset = { borderColor: 'var(--ds-border)', background: 'var(--ds-inset-bg)' };
const warnBadge = { background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' };
const quietBadge = { background: 'var(--ds-inset-bg)', color: 'var(--ds-text-secondary)' };
</script>

<template>
    <TelegramScreen
        :nav="nav"
        :title="t.title ?? ''"
        :subtitle="bot ? `@${bot.username}` : ''"
        :tabs="tabs"
        :notice="notice"
        :problem="publishing ? '' : problem"
    >
        <template v-if="bot && !readonly" #actions>
            <span
                data-testid="templates-state"
                class="text-xs"
                :style="{ color: 'var(--ds-text-secondary)' }"
                >{{
                    changes.length
                        ? fill(t.changed_summary, { count: changes.length })
                        : t.no_changes
                }}</span
            >
            <button
                type="button"
                data-action="send-test"
                :disabled="unwritten || forAgents"
                class="min-h-[44px] rounded-lg border px-4 text-sm font-medium disabled:opacity-60"
                :style="quiet"
                @click="testing = true"
            >
                {{ t.send_test }}
            </button>
            <button
                type="button"
                data-action="publish-templates"
                :disabled="!changes.length"
                class="min-h-[44px] rounded-lg px-4 text-sm font-semibold"
                :style="changes.length ? strong : quietBadge"
                @click="openPublish"
            >
                {{ t.publish_changes }}
            </button>
        </template>

        <BotPicker page="templates" :bots="bots" :current="bot?.id ?? null" :words="shared" />

        <template v-if="bot">
            <!-- read-only below 1024 (the E13/J19 pattern, owner ruling) -->
            <p
                v-if="readonly"
                data-frame="E07-readonly"
                class="mt-3 rounded-lg border px-3 py-2 text-xs"
                :style="{ ...inset, color: 'var(--ds-text-secondary)' }"
            >
                <span class="font-medium" :style="{ color: 'var(--ds-text-primary)' }">{{
                    t.readonly_notice
                }}</span>
                {{ t.readonly_body }}
            </p>

            <div class="mt-4 flex flex-wrap items-center gap-2" role="group" :aria-label="t.title">
                <button
                    v-for="l in languages"
                    :key="l"
                    type="button"
                    :aria-pressed="lang === l"
                    :data-language="l"
                    class="min-h-[44px] rounded-lg border px-4 text-sm font-medium"
                    :style="lang === l ? { ...strong, borderColor: 'var(--ds-accent)' } : quiet"
                    @click="lang = l"
                >
                    {{ languageName(l) }}
                    <span
                        class="ms-1 rounded-full px-2 py-0.5 text-[10px] font-semibold"
                        :style="complete(l) ? quietBadge : warnBadge"
                        >{{ written(l) }}/{{ requiredKeys.length }}</span
                    >
                </button>
            </div>

            <div
                class="mt-4 grid gap-5"
                :class="wide ? 'grid-cols-[230px_1fr_260px]' : 'grid-cols-1'"
            >
                <!-- E07 — the six messages, by job -->
                <section data-frame="E07" class="rounded-xl border p-3" :style="pane">
                    <h2 class="text-xs font-semibold">{{ t.list_title }}</h2>
                    <ul class="mt-2 space-y-1">
                        <li v-for="key in requiredKeys" :key="key">
                            <button
                                type="button"
                                :data-template="key"
                                :aria-pressed="selectedKey === key"
                                class="w-full rounded-lg border px-3 py-2 text-start"
                                :style="
                                    selectedKey === key
                                        ? {
                                              borderColor: 'var(--ds-accent)',
                                              borderWidth: '2px',
                                              background: 'var(--ds-panel-soft)',
                                          }
                                        : pane
                                "
                                @click="selectedKey = key"
                            >
                                <span class="flex flex-wrap items-center justify-between gap-1">
                                    <span class="text-xs font-medium">{{ t[`job_${key}`] }}</span>
                                    <span
                                        v-if="isChanged(lang, key)"
                                        class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                        :style="warnBadge"
                                        >{{ t.changed_badge }}</span
                                    >
                                    <span
                                        v-else-if="wording(lang, key)?.on === false"
                                        class="rounded-full border px-2 py-0.5 text-[10px]"
                                        :style="{ ...quietBadge, borderColor: 'var(--ds-border)' }"
                                        >{{ t.off_badge }}</span
                                    >
                                    <span
                                        v-else-if="gapOf(key)"
                                        class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                        :style="warnBadge"
                                        >{{
                                            fill(t.missing_badge, { language: gapOf(key) ?? '' })
                                        }}</span
                                    >
                                    <span
                                        v-else-if="wording(lang, key)?.edited"
                                        class="rounded-full px-2 py-0.5 text-[10px]"
                                        :style="quietBadge"
                                        >{{ t.edited_badge }}</span
                                    >
                                </span>
                                <span
                                    class="mt-0.5 block font-mono text-[10px]"
                                    :style="{ color: 'var(--ds-text-secondary)' }"
                                    >{{ key }}</span
                                >
                            </button>
                        </li>
                    </ul>
                </section>

                <!-- the editor (E07/E08/E11) -->
                <section class="min-w-0 rounded-xl border p-4" :style="pane">
                    <h2 class="text-sm font-semibold">{{ t[`job_${selectedKey}`] }}</h2>
                    <p class="font-mono text-[10px]" :style="{ color: 'var(--ds-text-secondary)' }">
                        {{ selectedKey }} · {{ lang }}
                    </p>
                    <p
                        v-if="notFromThisBot"
                        data-testid="only-business"
                        class="mt-2 text-xs"
                        :style="{ color: 'var(--ds-text-secondary)' }"
                    >
                        {{ fill(notFromThisBot, { bot: bot.username }) }}
                    </p>

                    <p
                        data-testid="when-sent"
                        class="mt-2 text-xs"
                        :style="{ color: 'var(--ds-text-secondary)' }"
                    >
                        {{ t[`when_${selectedKey}`] }}
                    </p>
                    <p
                        v-if="off || !unwritten"
                        data-testid="use-state"
                        role="status"
                        class="mt-2 rounded-lg border px-3 py-2 text-xs font-medium"
                        :style="off ? { ...warnBadge, borderColor: 'var(--ds-warn-text)' } : inset"
                    >
                        {{
                            stops
                                ? t.stopping
                                : off
                                  ? t.state_off
                                  : current?.own
                                    ? t.state_own
                                    : t.state_shipped
                        }}
                    </p>
                    <button
                        v-if="!readonly && !off && switchedKeys.includes(selectedKey)"
                        type="button"
                        :data-action="stops ? 'keep-sending' : 'stop-sending'"
                        class="mt-2 min-h-[44px] rounded-lg border px-3 text-xs font-medium"
                        :style="quiet"
                        @click="stops ? keepSending() : stop()"
                    >
                        {{ stops ? t.keep_sending : t.stop }}
                    </button>

                    <!-- E11 — no words in this language yet -->
                    <div
                        v-if="unwritten && !off"
                        data-frame="E11"
                        role="status"
                        class="mt-3 rounded-lg border px-3 py-2 text-xs"
                        :style="{ ...warnBadge, borderColor: 'var(--ds-warn-text)' }"
                    >
                        <strong>{{
                            fill(t.missing_title, { language: languageName(lang) })
                        }}</strong>
                        {{ t.missing_body }}
                    </div>

                    <label class="mt-3 block text-xs font-medium" for="template-editor">{{
                        t.your_wording
                    }}</label>
                    <textarea
                        id="template-editor"
                        ref="editor"
                        v-model="text"
                        rows="5"
                        :lang="lang"
                        :readonly="readonly || stops"
                        :placeholder="unwritten ? t.write_here : undefined"
                        :aria-invalid="trouble ? true : undefined"
                        :aria-describedby="trouble ? 'template-trouble' : undefined"
                        class="mt-1 w-full rounded-lg border px-3 py-2 text-sm"
                        :style="{
                            borderColor: trouble
                                ? 'var(--ds-danger-text)'
                                : 'var(--ds-border-strong)',
                            borderStyle: unwritten && !text ? 'dashed' : 'solid',
                            background: readonly ? 'var(--ds-inset-bg)' : 'var(--ds-panel-bg)',
                            color: 'var(--ds-text-primary)',
                        }"
                    ></textarea>

                    <!-- E08 — variables, count, and what is wrong with the text -->
                    <div class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                        <template v-if="!readonly">
                            <span :style="{ color: 'var(--ds-text-secondary)' }">{{
                                t.insert_label
                            }}</span>
                            <button
                                v-for="(max, v) in variables"
                                :key="v"
                                type="button"
                                :data-insert="v"
                                class="min-h-[44px] rounded-full border px-3 font-mono text-[11px]"
                                :style="quiet"
                                @click="insert(String(v))"
                                v-text="'{{' + v + '}}'"
                            ></button>
                        </template>
                        <span class="ms-auto" :style="{ color: 'var(--ds-text-secondary)' }">{{
                            fill(t.characters, { count: [...text].length })
                        }}</span>
                    </div>
                    <div
                        v-if="trouble"
                        id="template-trouble"
                        data-frame="E08"
                        role="alert"
                        class="mt-2 rounded-lg border px-3 py-2 text-xs"
                        :style="{
                            borderColor: 'var(--ds-danger-border)',
                            background: 'var(--ds-danger-bg)',
                            color: 'var(--ds-danger-text)',
                        }"
                    >
                        <template v-if="trouble === 'variable'">
                            <strong>{{ t.unknown_var_title }}</strong> {{ t.unknown_var_body }}
                            <button
                                v-if="!readonly"
                                type="button"
                                data-action="use-instead"
                                class="mt-1 block min-h-[44px] rounded-lg border px-3 font-medium"
                                :style="{ borderColor: 'var(--ds-danger-border)' }"
                                @click="useKnownName"
                            >
                                {{ t.use_instead }}
                            </button>
                        </template>
                        <template v-else>{{
                            trouble === 'dead_end'
                                ? t.dead_end
                                : fill(t[`trouble_${trouble}`], { max: maxLength })
                        }}</template>
                    </div>
                    <button
                        v-if="isChanged(lang, selectedKey) && !readonly && !stops"
                        type="button"
                        data-action="discard"
                        class="mt-2 min-h-[44px] rounded-lg border px-3 text-xs font-medium"
                        :style="quiet"
                        @click="delete edits[`${lang}.${selectedKey}`]"
                    >
                        {{ t.discard }}
                    </button>
                    <p
                        v-if="current?.at"
                        class="mt-2 text-[11px]"
                        :style="{ color: 'var(--ds-text-secondary)' }"
                    >
                        {{
                            fill(t.last_published, {
                                name: current.by ?? '',
                                when: when(current.at),
                            })
                        }}
                    </p>

                    <!-- the shipped wording beside the company's (the screen's first rule) -->
                    <div class="mt-4 rounded-lg border p-3" :style="inset">
                        <p v-if="shippedHere === null" class="text-xs">{{ t.no_shipped }}</p>
                        <template v-else>
                            <div class="flex items-center justify-between gap-2">
                                <span
                                    class="text-[10px] font-semibold uppercase tracking-wide"
                                    :style="{ color: 'var(--ds-text-secondary)' }"
                                    >{{ t.shipped_wording }}</span
                                >
                                <button
                                    v-if="!readonly && !stops && text !== shippedHere"
                                    type="button"
                                    data-action="reset-wording"
                                    class="min-h-[44px] rounded-lg border px-3 text-xs font-medium"
                                    :style="quiet"
                                    @click="text = shippedHere"
                                >
                                    {{
                                        off
                                            ? t.use_proposal
                                            : unwritten
                                              ? t.copy_as_start
                                              : t.reset_to_this
                                    }}
                                </button>
                            </div>
                            <p data-testid="shipped-wording" class="mt-1 text-xs" :lang="lang">
                                {{ shippedHere }}
                            </p>
                            <p
                                v-if="text === shippedHere && !off"
                                class="mt-1 text-[11px]"
                                :style="{ color: 'var(--ds-text-secondary)' }"
                            >
                                {{ t.never_customised }}
                            </p>
                        </template>
                    </div>

                    <!-- the message as it arrives -->
                    <template v-if="!forAgents">
                        <h3 class="mt-4 text-xs font-semibold">{{ t.how_it_arrives }}</h3>
                        <div
                            data-frame="E07-preview"
                            class="mt-1 rounded-lg border p-3"
                            :style="inset"
                        >
                            <div
                                :lang="lang"
                                class="max-w-[85%] whitespace-pre-wrap break-words rounded-xl rounded-bl-sm border px-3 py-2 text-xs leading-5"
                                :style="pane"
                            >
                                {{ preview }}
                            </div>
                            <p
                                class="mt-1 text-[10px]"
                                :style="{ color: 'var(--ds-text-secondary)' }"
                            >
                                @{{ bot.username }}
                            </p>
                        </div>
                        <p class="mt-1 text-[11px]" :style="{ color: 'var(--ds-text-secondary)' }">
                            {{ t.preview_note }}
                        </p>
                    </template>
                </section>

                <!-- sidebar: variables + propagation -->
                <div class="space-y-4">
                    <section class="rounded-xl border p-4" :style="pane">
                        <h2 class="text-xs font-semibold">{{ t.variables_title }}</h2>
                        <dl class="mt-2 space-y-2 text-xs">
                            <div v-for="(max, v) in variables" :key="v">
                                <dt class="font-mono text-[11px]" v-text="'{{' + v + '}}'"></dt>
                                <dd :style="{ color: 'var(--ds-text-secondary)' }">
                                    {{ t[`var_${v}`] }}
                                </dd>
                            </div>
                        </dl>
                        <p class="mt-2 text-[11px]" :style="{ color: 'var(--ds-text-secondary)' }">
                            {{ t.variables_note }}
                        </p>
                    </section>
                    <section
                        class="rounded-xl border p-4"
                        :style="{
                            borderColor: 'var(--ds-border)',
                            background: 'var(--ds-panel-soft)',
                        }"
                    >
                        <h2 class="text-xs font-semibold">{{ t.propagation_title }}</h2>
                        <p class="mt-1 text-[11px]" :style="{ color: 'var(--ds-text-secondary)' }">
                            {{ t.propagation_body }}
                        </p>
                    </section>
                </div>
            </div>

            <!-- §C — E09 commands + E10 /language gate -->
            <div class="mt-6 grid gap-5" :class="wide ? 'grid-cols-2' : 'grid-cols-1'">
                <section data-frame="E09" class="rounded-xl border p-4" :style="pane">
                    <h2 class="text-sm font-semibold">{{ t.commands_title }}</h2>
                    <!-- §13 (the S18 lesson): scrollable regions stay keyboard-reachable. -->
                    <div
                        class="mt-2 overflow-x-auto"
                        tabindex="0"
                        role="region"
                        :aria-label="t.commands_title"
                    >
                        <table class="w-full text-xs">
                            <thead>
                                <tr
                                    class="text-start text-[10px] uppercase tracking-wide"
                                    :style="{ color: 'var(--ds-text-secondary)' }"
                                >
                                    <th class="py-1.5 text-start">{{ t.col_command }}</th>
                                    <th class="py-1.5 text-start">{{ t.col_desc_en }}</th>
                                    <th class="py-1.5 text-start">{{ t.col_desc_am }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y" :style="{ borderColor: 'var(--ds-border)' }">
                                <tr v-for="c in commands" :key="c">
                                    <td class="py-2 font-mono">/{{ c }}</td>
                                    <td class="py-2">{{ t[`cmd_${c}`] }}</td>
                                    <td class="py-2">{{ t[`cmd_${c}_am`] ?? t[`cmd_${c}`] }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p
                        v-if="bot.mode === 'business'"
                        data-testid="commands-business"
                        class="mt-3 text-xs"
                    >
                        {{ t.commands_business }}
                    </p>
                    <div class="mt-3 rounded-lg border p-3 text-xs" :style="inset">
                        <p class="font-medium">{{ t.fixed_title }}</p>
                        <p class="mt-0.5" :style="{ color: 'var(--ds-text-secondary)' }">
                            {{ t.fixed_body }}
                        </p>
                    </div>
                </section>

                <section data-frame="E10" class="rounded-xl border p-4" :style="pane">
                    <h2 class="text-sm font-semibold">{{ t.gate_title }}</h2>
                    <ul class="mt-2 space-y-2">
                        <li
                            v-for="l in languages"
                            :key="`gate-${l}`"
                            :data-gate="l"
                            class="flex items-center justify-between gap-3 rounded-lg border px-3 py-2 text-xs"
                            :style="{ borderColor: 'var(--ds-border)' }"
                        >
                            <span>
                                <span class="font-medium">{{ languageName(l) }}</span>
                                <span
                                    class="mt-0.5 block"
                                    :style="{ color: 'var(--ds-text-secondary)' }"
                                >
                                    {{
                                        fill(t.messages_done, {
                                            done: written(l),
                                            total: requiredKeys.length,
                                        })
                                    }}
                                    <template v-if="l === 'am' && menuInEnglish > 0">
                                        · {{ fill(t.menu_in_english, { count: menuInEnglish }) }}
                                    </template>
                                </span>
                                <span class="mt-0.5 block">{{
                                    complete(l)
                                        ? t.gate_complete
                                        : fill(t.still_missing, { names: missingNames(l) })
                                }}</span>
                            </span>
                            <span
                                :data-offered="complete(l)"
                                class="flex-none rounded-full px-2.5 py-1 text-[10px] font-semibold"
                                :style="
                                    complete(l)
                                        ? {
                                              background: 'var(--ds-success-bg)',
                                              color: 'var(--ds-success-text)',
                                          }
                                        : warnBadge
                                "
                                >{{ complete(l) ? `✓ ${t.offered}` : t.not_offered }}</span
                            >
                        </li>
                    </ul>
                    <template v-if="firstGap">
                        <p class="mt-2 text-[11px]" :style="{ color: 'var(--ds-text-secondary)' }">
                            {{ t.gate_note }}
                        </p>
                        <button
                            v-if="!readonly"
                            type="button"
                            data-action="fill-gaps"
                            class="mt-1 min-h-[44px] text-xs font-medium underline"
                            @click="openGap"
                        >
                            {{ t.fill_gaps }}
                        </button>
                    </template>
                </section>
            </div>

            <!-- §B — publish names every message it changes -->
            <TelegramDialog
                v-if="publishing"
                data-frame="E07-publish"
                :title="fill(t.publish_title, { count: changes.length })"
                :cancel="t.keep_editing ?? ''"
                :confirm="(busy ? t.working : t.publish_changes) ?? ''"
                action="publish-templates-confirm"
                :disabled="busy !== '' || !changes.length || changes.some((c) => c.problem)"
                :problem="problem || (changes.some((c) => c.problem) ? (t.fix_first ?? '') : '')"
                @confirm="publish"
                @cancel="publishing = false"
            >
                <ul class="mt-2 space-y-1 text-sm">
                    <li v-for="c in changes" :key="`${c.language}.${c.key}`">
                        {{ c.problem ? '!' : '·' }} {{ t[`job_${c.key}`] }} ·
                        {{ languageName(c.language) }}
                        <template v-if="c.body === null">· {{ t.stop_line }}</template>
                    </li>
                </ul>
                <p
                    v-for="key in turningOn"
                    :key="key"
                    data-testid="turns-on"
                    class="mt-3 rounded-lg border px-3 py-2 text-xs"
                    :style="{ ...warnBadge, borderColor: 'var(--ds-warn-text)' }"
                >
                    {{ fill(t.turns_on, { name: t[`job_${key}`] ?? '' }) }}
                </p>
                <p class="mt-3 rounded-lg border p-3 text-xs" :style="inset">
                    {{ fill(t.publish_note, { bot: bot.username }) }}
                </p>
            </TelegramDialog>
            <SendTestDialog
                v-if="testing"
                :bot="bot"
                :words="shared"
                :message="{
                    key: selectedKey,
                    language: lang,
                    name: t[`job_${selectedKey}`] ?? '',
                    languageName: languageName(lang),
                }"
                @done="tested"
            />
        </template>
    </TelegramScreen>
</template>
