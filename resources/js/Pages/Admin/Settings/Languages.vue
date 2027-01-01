<script setup lang="ts">
// B6-S14 N09 to N11: the languages of the company. What a language still needs stands before the
// switch, not after it; offering it to customers is only possible when the company's own texts are
// complete in it (Doc 16 FR-07), and the server checks that again.
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import SettingsShell, { type MenuRow } from '@/Components/Settings/SettingsShell.vue';
import TextTabs from '@/Components/Settings/TextTabs.vue';
import SettingConfirm from '@/Components/Settings/SettingConfirm.vue';
import SettingRow, { type Row } from '@/Components/Settings/SettingRow.vue';
import { useSettingRows } from '@/Components/Settings/settingRows';
import { ask, choice, text, type Texts } from '@/Components/Settings/screens';

interface Language {
    code: string;
    own: string;
    name: string;
    on: boolean;
    customers: boolean;
    readiness: {
        translated: number;
        texts: number;
        percent: number;
        parts: { part: string; label: string; done: number; of: number }[];
        ready: boolean;
    };
}
const props = defineProps<{
    copy: Texts;
    shell: Texts;
    can: Record<string, boolean>;
    menu: MenuRow[];
    default: string;
    chain: { own: string; name: string }[];
    row: Row[];
    rowCopy: Texts;
    words: Texts;
    languages: Language[];
}>();
const t = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'languages.' + path, vars);
const may = props.can['languages.manage'] === true;
const says = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.rowCopy, key, vars);
const desk = useSettingRows({
    rows: () => props.row,
    shell: () => props.shell,
    say: says,
    reload: ['row', 'languages', 'default', 'chain'],
});
const { chosen, panels, problems, waits, note, changes } = desk;
const mayDefault = props.can['settings.edit'] === true;
const busy = ref('');
const said = ref('');
const problem = ref('');

const gaps = (l: Language): number => l.readiness.parts.filter((p) => p.done < p.of).length;
const fixed = (l: Language): boolean => l.code === 'en' || l.code === props.default;
const fill = (l: Language, part: string): string =>
    part === 'survey' || part === 'bots' || part === 'welcome' || part === 'regulated'
        ? `/admin/settings/texts?language=${l.code}&show=own`
        : `/admin/settings/texts?language=${l.code}`;
const number = (n: number): string => n.toLocaleString('en');

async function change(l: Language, on: boolean, customers: boolean): Promise<void> {
    busy.value = l.code;
    said.value = '';
    const r = await ask(props.shell, 'PUT', '/admin/settings/languages/' + l.code, {
        on,
        customers,
    });
    busy.value = '';
    problem.value = r.problem;
    if (r.ok) said.value = t('changed');
    router.reload({ only: ['languages', 'default'] });
}
</script>

<template>
    <SettingsShell
        :shell="shell"
        :menu="menu"
        active="languages"
        :title="t('title')"
        :sub="t('lead')"
        chip="languages.manage"
        phone
    >
        <TextTabs :copy="copy" active="languages" />
        <p v-if="!may" class="set-note">{{ t('needs_right') }}</p>
        <p v-if="said" class="set-good" role="status">{{ said }}</p>
        <p v-if="problem" class="set-bad" role="alert" data-testid="language-problem">
            {{ problem }}
        </p>

        <article
            v-for="l in languages"
            :key="l.code"
            class="set-card pad lang"
            :data-testid="'language-' + l.code"
        >
            <div class="lang-h">
                <div>
                    <h2 :lang="l.code">
                        {{ l.own }}
                        <span v-if="l.own !== l.name" class="set-muted">· {{ l.name }}</span>
                    </h2>
                    <p class="set-muted">
                        <template v-if="l.code === props.default">{{ t('default') }} · </template
                        ><template v-if="l.code === 'en'">{{ t('fallback') }}</template
                        ><template v-else>{{
                            l.customers
                                ? t('state_customers')
                                : l.on
                                  ? t('state_team')
                                  : t('state_off')
                        }}</template>
                        · {{ t('percent', { percent: l.readiness.percent }) }}
                    </p>
                </div>
                <span v-if="fixed(l)" class="set-chip">🔒 {{ t('cannot_off') }}</span>
                <button
                    v-else
                    type="button"
                    role="switch"
                    class="sw"
                    :aria-checked="l.on"
                    :aria-label="t('for_team') + ': ' + l.own"
                    :disabled="!may || busy === l.code"
                    :data-testid="'language-on-' + l.code"
                    @click="change(l, !l.on, false)"
                >
                    <span class="sw-k" aria-hidden="true" /><span class="sw-t">{{
                        t('for_team')
                    }}</span>
                </button>
            </div>

            <div v-if="!fixed(l) && l.on" class="lang-r" :data-testid="'readiness-' + l.code">
                <h2>{{ t(l.customers ? 'live_title' : 'ready_title', { language: l.own }) }}</h2>
                <p>
                    {{
                        t('percent_long', {
                            percent: l.readiness.percent,
                            done: number(l.readiness.translated),
                            all: number(l.readiness.texts),
                        })
                    }}
                    <a
                        v-if="l.readiness.translated < l.readiness.texts"
                        class="set-link"
                        :href="fill(l, 'texts')"
                        >{{ t('fill') }}</a
                    >
                </p>
                <b>{{ t('own_texts') }}</b>
                <ul>
                    <li
                        v-for="p in l.readiness.parts"
                        :key="p.part"
                        :data-testid="'part-' + p.part"
                    >
                        <span>{{ p.label }}</span>
                        <span class="set-chip" :class="p.done < p.of ? 'warn' : 'ok'">{{
                            p.done < p.of ? t('of', { done: p.done, of: p.of }) : t('complete')
                        }}</span>
                        <a v-if="p.done < p.of" class="set-link" :href="fill(l, p.part)">{{
                            t('fill')
                        }}</a>
                    </li>
                </ul>
                <p :class="gaps(l) ? 'set-note warn' : 'set-good'">
                    <span
                        ><b>{{
                            gaps(l)
                                ? choice(t(l.customers ? 'not_whole' : 'not_ready'), gaps(l))
                                : t('is_ready')
                        }}</b
                        ><br />{{ t('why') }}</span
                    >
                </p>
                <div class="set-acts">
                    <button
                        v-if="!l.customers"
                        type="button"
                        class="set-btn p"
                        :disabled="!may || gaps(l) > 0 || busy === l.code"
                        :data-testid="'offer-' + l.code"
                        @click="change(l, true, true)"
                    >
                        {{ t('enable') }}
                    </button>
                    <button
                        v-else
                        type="button"
                        class="set-btn"
                        :disabled="!may || busy === l.code"
                        :data-testid="'withdraw-' + l.code"
                        @click="change(l, true, false)"
                    >
                        {{ t('disable_customers') }}
                    </button>
                    <a v-if="gaps(l)" class="set-btn" :href="fill(l, 'bots')">{{
                        t('fill_gaps')
                    }}</a>
                </div>
            </div>
        </article>

        <section class="set-card pad lang" data-testid="chain">
            <h2>{{ t('chain_title') }}</h2>
            <p class="chain">
                <span class="set-chip">{{ t('chain_own') }}</span>
                <template v-for="(c, i) in chain" :key="i">
                    <span aria-hidden="true">→</span>
                    <span class="set-chip">{{
                        i === 0 ? t('chain_default', { language: c.own }) : c.own
                    }}</span>
                </template>
            </p>
            <p>{{ t('chain_body') }}</p>
            <p v-if="note" class="set-good" role="status">{{ note }}</p>
            <SettingRow
                v-for="one in row"
                :key="one.key"
                :row="one"
                :copy="rowCopy"
                :model-value="one.key in chosen ? chosen[one.key] : one.value"
                :changed="one.key in chosen"
                :may="mayDefault"
                :panel="panels[one.key]"
                :problem="problems[one.key]"
                :waiting="waits[one.key]"
                @update:model-value="desk.change(one, $event)"
                @reset="desk.reset(one)"
            />
            <span v-if="changes.length" class="set-acts">
                <button type="button" class="set-btn p" data-testid="save" @click="desk.save">
                    {{ choice(says('save'), changes.length) }}
                </button>
                <button type="button" class="set-btn" @click="desk.discard">
                    {{ says('discard') }}
                </button>
            </span>
            <SettingConfirm :desk="desk" :words="words" :four-eyes="false" />
        </section>
    </SettingsShell>
</template>

<style scoped>
.lang {
    display: grid;
    gap: 10px;
}
.lang p {
    margin: 0;
}
.lang-h {
    display: flex;
    gap: 12px;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
}
.lang-r {
    display: grid;
    gap: 8px;
    border-block-start: 1px solid var(--ds-border-soft);
    padding-block-start: 12px;
}
.lang-r ul {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 6px;
}
.lang-r li {
    display: flex;
    gap: 10px;
    align-items: center;
    flex-wrap: wrap;
}
.chain {
    display: flex;
    gap: 8px;
    align-items: center;
    flex-wrap: wrap;
}
</style>
