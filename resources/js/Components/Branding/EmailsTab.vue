<script setup lang="ts">
// Doc 16 T-02, FS-02, SEC-02 (B7-S14): the frame around every email, each email as it would arrive, a test
// to the person's own inbox, and one email put back by itself.
import { computed, onMounted, ref, watch } from 'vue';
import AskDialog from '../Settings/AskDialog.vue';
import { ask, text, type Texts } from '../Settings/screens';
import MailFrame from './MailFrame.vue';
import PerLanguage from './PerLanguage.vue';
import type { Editor } from './desk';
import type { Language, Version } from './types';

export interface Email {
    key: string;
    name: string;
    audience: 'staff' | 'customer';
    languages: string[];
    held: { version: number; by: string | null; at: string; published: string } | null;
    about: string;
}
const props = defineProps<{
    desk: Editor;
    emails: Email[];
    versions: Version[];
    names: Record<string, string>;
    copy: Texts;
    shell: Texts;
    languages: Language[];
    limits: Record<string, number>;
    can: boolean;
    badLanguages: (path: string) => string[];
}>();
const e = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'emails.' + key, vars);
const p = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'pane.' + key, vars);
const BASE = '/admin/settings/branding/emails/';
const list = ref(props.emails);
const chosen = ref(props.emails[0]?.key ?? '');
const email = computed(() => list.value.find((m) => m.key === chosen.value) ?? null);
const language = ref(props.languages[0]?.code ?? 'en');
const seen = ref<{ subject: string; html: string | null; text: string; from: string } | null>(null);
const failed = ref(false);
const plain = ref(false);
const said = ref('');
const problem = ref('');
const busy = ref(false);
const theme = computed(() => props.desk.draft.theme);
const locked = computed(() => !props.desk.open.value);
/** SEC-02: where each link of the email leads, in letters, for eyes and for a screen reader. */
const links = computed(() =>
    [
        ...new DOMParser()
            .parseFromString(
                (seen.value?.html ?? '').replaceAll(' style="', ' data-look="'),
                'text/html',
            )
            .querySelectorAll('a[href]'),
    ]
        .map((a) => ({ label: a.textContent?.trim() ?? '', url: a.getAttribute('href') ?? '' }))
        .filter((l, i, all) => l.label !== l.url && all.findIndex((o) => o.url === l.url) === i),
);
let turn = 0;

async function look(): Promise<void> {
    const mine = ++turn;
    failed.value = false;
    const version = email.value?.held ? `&version=${email.value.held.version}` : '';
    const r = await ask(
        props.shell,
        'GET',
        `${BASE}${chosen.value}?language=${language.value}${version}`,
    );
    if (mine !== turn) return;
    seen.value = r.ok ? (r.json as unknown as typeof seen.value) : null;
    failed.value = !r.ok || (r.json.html === null && !plain.value);
}
onMounted(look);
watch(
    [chosen, language, () => props.desk.draft.desk.revision, () => email.value?.held],
    () => void look(),
);

async function test(): Promise<void> {
    busy.value = true;
    said.value = problem.value = '';
    await props.desk.flush();
    const r = await ask(props.shell, 'POST', `${BASE}${chosen.value}/test`, {
        language: language.value,
    });
    busy.value = false;
    problem.value = r.problem;
    if (r.ok) said.value = String(r.json.message ?? '');
}

const holding = ref(false);
const version = ref(props.versions[0]?.version ?? 0);
async function hold(reason: string): Promise<void> {
    busy.value = true;
    const r = await ask(props.shell, 'POST', `${BASE}${chosen.value}/hold`, {
        version: Number(version.value),
        reason,
    });
    busy.value = false;
    problem.value = r.problem;
    if (r.ok) {
        list.value = r.json.emails as Email[];
        holding.value = false;
    }
}
async function release(): Promise<void> {
    const r = await ask(props.shell, 'DELETE', `${BASE}${chosen.value}/hold`);
    problem.value = r.problem;
    if (r.ok) list.value = r.json.emails as Email[];
}
</script>

<template>
    <section class="set-card pad br-stack">
        <h2>{{ e('frame') }}</h2>
        <PerLanguage
            id="email-address"
            :label="names.email_address ?? ''"
            :languages="languages"
            :values="theme.email.address"
            :most="limits['email.address'] ?? 300"
            :lines="3"
            :locked="locked"
            :bad="badLanguages('email.address')"
            @set="(code, value) => desk.set('email.address.' + code, value)"
        />
        <PerLanguage
            id="email-legal"
            :label="names.email_legal ?? ''"
            :help="e('legal_help')"
            :languages="languages"
            :values="theme.email.legal"
            :most="limits['email.legal'] ?? 300"
            :locked="locked"
            :bad="badLanguages('email.legal')"
            @set="(code, value) => desk.set('email.legal.' + code, value)"
        />
        <p class="set-muted">{{ e('limits') }}</p>
    </section>
    <div class="br-mails">
        <section class="set-card pad">
            <h2>{{ e('list') }}</h2>
            <ul class="br-list">
                <li v-for="m in list" :key="m.key">
                    <button
                        type="button"
                        :aria-pressed="m.key === chosen"
                        :data-testid="'email-' + m.key"
                        @click="chosen = m.key"
                    >
                        <b>{{ m.name }}</b>
                        <span class="set-muted">{{
                            e(m.audience === 'staff' ? 'for_staff' : 'for_customers')
                        }}</span>
                        <span v-if="m.held" class="set-chip warn">{{
                            e('held_chip', { version: m.held.version })
                        }}</span>
                        <template v-for="l in languages" :key="l.code">
                            <span v-if="!m.languages.includes(l.code)" class="set-chip warn">{{
                                e('missing', { language: l.name })
                            }}</span>
                        </template>
                    </button>
                </li>
            </ul>
        </section>
        <section v-if="email" class="set-card pad br-stack" data-testid="email-preview">
            <div class="br-row">
                <h2>{{ email.name }}</h2>
                <span class="br-seg" role="group" :aria-label="p('language')">
                    <button
                        v-for="l in languages"
                        :key="l.code"
                        type="button"
                        :aria-pressed="language === l.code"
                        :lang="l.code"
                        @click="language = l.code"
                    >
                        {{ l.name }}
                    </button>
                </span>
                <span class="br-seg">
                    <button type="button" :aria-pressed="!plain" @click="plain = false">
                        {{ p('html') }}
                    </button>
                    <button
                        type="button"
                        :aria-pressed="plain"
                        data-testid="email-plain"
                        @click="plain = true"
                    >
                        {{ p('plain') }}
                    </button>
                </span>
            </div>
            <p class="set-muted">{{ email.about }}</p>
            <div v-if="email.held" class="br-find" role="note" data-testid="email-held">
                <b>{{ e('held_chip', { version: email.held.version }) }}</b>
                <p>
                    {{
                        e('held_body', {
                            version: email.held.version,
                            published: email.held.published,
                        })
                    }}
                </p>
                <button v-if="can" type="button" class="set-btn sm" @click="release">
                    {{ e('release') }}
                </button>
            </div>
            <template v-if="seen">
                <p class="set-muted">
                    {{ p('from') }} <b>{{ seen.from }}</b
                    ><br />{{ p('subject') }} <b data-testid="email-subject">{{ seen.subject }}</b>
                </p>
                <pre v-if="plain" class="br-plain" :lang="language">{{ seen.text }}</pre>
                <MailFrame
                    v-else-if="seen.html"
                    :html="seen.html"
                    :title="email.name"
                    :lang="language"
                />
                <div v-if="!plain && links.length" class="set-muted" data-testid="email-links">
                    <b>{{ p('links') }}</b>
                    <ul>
                        <li v-for="l in links" :key="l.url + l.label">
                            {{ l.label }}: {{ l.url }}
                        </li>
                    </ul>
                </div>
            </template>
            <div v-else-if="!failed" class="set-skel" aria-busy="true" />
            <div v-if="failed" class="br-find stop" role="alert">
                <b>{{ p('failed') }}</b>
                <p>{{ p('failed_body') }}</p>
                <button type="button" class="set-btn sm" @click="look">{{ p('again') }}</button>
            </div>
            <div v-if="can" class="set-acts">
                <button
                    type="button"
                    class="set-btn sm"
                    :disabled="busy"
                    data-testid="email-test"
                    @click="test"
                >
                    {{ e('test') }}
                </button>
                <button
                    v-if="!email.held"
                    type="button"
                    class="set-btn sm"
                    data-testid="email-hold"
                    @click="holding = true"
                >
                    {{ e('hold') }}
                </button>
                <a class="set-btn sm" href="/admin/settings/texts?state=all&q=emails.">{{
                    e('texts')
                }}</a>
            </div>
            <p v-if="said" class="set-good" role="status" data-testid="email-sent">{{ said }}</p>
            <p v-if="problem" class="set-bad" role="alert">{{ problem }}</p>
            <p class="set-muted">{{ e('always') }}</p>
        </section>
    </div>
    <AskDialog
        v-if="holding && email"
        :title="e('hold_title', { email: email.name })"
        :yes="e('hold_yes')"
        :no="text(copy, 'cancel')"
        :busy="busy || versions.length === 0"
        :problem="problem"
        :reason-label="e('hold_reason')"
        testid="hold-ask"
        @no="holding = false"
        @yes="hold($event.reason)"
    >
        <p>{{ versions.length ? e('hold_body') : e('hold_none') }}</p>
        <label v-if="versions.length" class="br-f">
            <span class="br-label">{{ e('hold_version') }}</span>
            <select v-model="version" data-testid="hold-version">
                <option v-for="v in versions" :key="v.version" :value="v.version">
                    {{ v.version }} · {{ v.at }} · {{ v.what }}
                </option>
            </select>
        </label>
    </AskDialog>
</template>
