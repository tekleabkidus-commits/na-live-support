<script setup lang="ts">
// B6-S11 J01 to J19: one group of settings, made from the registry.
import { computed, ref } from 'vue';
import PendingList, { type Pending } from '@/Components/Settings/PendingList.vue';
import SettingConfirm from '@/Components/Settings/SettingConfirm.vue';
import SettingRow, { type Row } from '@/Components/Settings/SettingRow.vue';
import SettingsShell, { type MenuRow } from '@/Components/Settings/SettingsShell.vue';
import SignInPlaces, { type PlaceRole } from '@/Components/Settings/SignInPlaces.vue';
import { useSettingRows } from '@/Components/Settings/settingRows';
import { choice, text, useWide, type Texts } from '@/Components/Settings/screens';

const props = defineProps<{
    copy: Texts;
    shell: Texts;
    words: Texts;
    can: Record<string, boolean>;
    menu: MenuRow[];
    group: string;
    title: string;
    help: string;
    fourEyes: boolean;
    page: { rows: Row[]; links: { label: string; body: string; href: string }[] };
    pending: Pending[];
    quotas: {
        mark: number;
        bars: {
            key: string;
            label: string;
            said: string | null;
            percent: number | null;
            state: string;
        }[];
    } | null;
    company: string;
    places: { roles: PlaceRole[]; here: string; copy: Texts } | null;
    start: { key: string; label: string; done: boolean; href: string | null }[] | null;
}>();

const t = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, path, vars);
const w = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.words, path, vars);
const wide = useWide();
const mayEdit = computed(() => props.can['settings.edit'] === true && wide.value);

const desk = useSettingRows({
    rows: () => props.page.rows,
    shell: () => props.shell,
    say: t,
    reload: ['page', 'pending', 'start', 'menu'],
});
const { chosen, panels, problems, waits, failed, note, busy, free, held, changes, partly } = desk;
const { change, discard, save, send, reset } = desk;

const startHidden = ref(false);
</script>

<template>
    <SettingsShell
        :shell="shell"
        :menu="menu"
        :active="group"
        :title="title"
        :sub="help"
        :chip="can['settings.edit'] ? 'settings.edit' : 'settings.view'"
    >
        <template v-if="mayEdit && changes.length > 0" #actions>
            <button type="button" class="set-btn" data-testid="discard" @click="discard">
                {{ t('discard') }}
            </button>
            <button
                type="button"
                class="set-btn p"
                :disabled="busy"
                data-testid="save"
                @click="save"
            >
                {{ busy ? t('saving') : choice(t('save'), changes.length) }}
            </button>
        </template>

        <p v-if="can['settings.edit'] !== true" class="set-note">{{ t('read_only') }}</p>
        <p v-if="partly" class="set-bad" role="alert" data-testid="partly">
            {{ partly }}
            <button type="button" class="set-link" data-testid="retry" @click="send('', failed)">
                {{ t('retry') }}
            </button>
        </p>
        <p v-else-if="note" class="set-good" role="status" data-testid="saved">{{ note }}</p>

        <PendingList
            :pending="pending"
            :words="words"
            :shell="shell"
            base="/admin/settings/changes"
        />

        <section v-if="start && !startHidden" class="set-card pad start" data-testid="start-list">
            <h2>{{ w('start.title') }}</h2>
            <p class="set-help">
                {{ w('start.body', { company }) }}
            </p>
            <ul>
                <li v-for="step in start" :key="step.key" :class="{ done: step.done }">
                    <span aria-hidden="true">{{ step.done ? '✓' : '○' }}</span>
                    <span>{{ step.label }}</span>
                    <span v-if="step.done" class="set-muted">{{ w('start.done') }}</span>
                    <a v-else-if="step.href" class="set-link" :href="step.href">{{
                        w('start.go')
                    }}</a>
                </li>
            </ul>
            <button type="button" class="set-link" @click="startHidden = true">
                {{ w('start.hide') }}
            </button>
        </section>

        <section v-if="quotas" class="set-card pad bars" data-testid="quota-bars">
            <h2>{{ w('quota.title') }}</h2>
            <div
                v-for="bar in quotas.bars"
                :key="bar.key"
                class="bar"
                :data-testid="'quota-' + bar.key"
            >
                <div class="bar-h">
                    <b>{{ bar.label }}</b
                    ><span>{{ bar.said ?? w('quota.unknown') }}</span>
                </div>
                <div
                    v-if="bar.percent !== null"
                    class="bar-b"
                    role="meter"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    :aria-valuenow="bar.percent"
                    :aria-label="bar.label"
                >
                    <span
                        class="bar-f"
                        :class="bar.state"
                        :style="{ inlineSize: bar.percent + '%' }"
                    />
                    <span class="bar-m" :style="{ insetInlineStart: quotas.mark + '%' }" />
                </div>
                <div v-if="bar.percent !== null" class="set-muted bar-h">
                    <span
                        >{{ w('quota.percent', { percent: bar.percent })
                        }}<template v-if="bar.state === 'past'"> · {{ w('quota.past') }}</template
                        ><template v-if="bar.state === 'full'">
                            · {{ w('quota.full') }}</template
                        ></span
                    ><span>▲ {{ w('quota.mark', { percent: quotas.mark }) }}</span>
                </div>
            </div>
            <p class="set-muted">{{ w('quota.explain', { percent: quotas.mark }) }}</p>
        </section>

        <section v-if="free.length" class="set-card" data-testid="setting-rows">
            <SettingRow
                v-for="row in free"
                :key="row.key"
                :row="row"
                :copy="copy"
                :model-value="row.key in chosen ? chosen[row.key] : row.value"
                :changed="row.key in chosen"
                :may="mayEdit"
                :panel="panels[row.key]"
                :counted="w('confirm.counted')"
                :problem="problems[row.key]"
                :waiting="waits[row.key]"
                @update:model-value="change(row, $event)"
                @reset="reset(row)"
            />
        </section>

        <SignInPlaces
            v-if="places"
            :roles="places.roles"
            :here="places.here"
            :copy="places.copy"
            :shell="shell"
            :may="mayEdit && can['admin.roles.manage'] === true"
        />

        <a v-for="link in page.links" :key="link.href + link.label" :href="link.href" class="cross">
            <span
                ><b>{{ link.label }}</b
                ><br />{{ link.body }}</span
            ><span aria-hidden="true">↗</span>
        </a>

        <details v-if="held.length" class="set-card held" data-testid="held">
            <summary>{{ choice(t('held_title'), held.length) }}</summary>
            <p class="set-help">{{ t('held_body') }}</p>
            <SettingRow
                v-for="row in held"
                :key="row.key"
                :row="row"
                :copy="copy"
                :model-value="row.value"
                :changed="false"
                :may="false"
            />
        </details>

        <SettingConfirm :desk="desk" :words="words" :four-eyes="fourEyes" />
    </SettingsShell>
</template>

<style scoped>
.cross {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    border: 1px dashed var(--ds-border-strong);
    border-radius: 10px;
    color: var(--ds-text-secondary);
    text-decoration: none;
}
.cross b {
    color: var(--ds-text-primary);
}
.held > summary {
    padding: 12px 16px;
    font-weight: 600;
    cursor: pointer;
}
.held > .set-help {
    margin: 0;
    padding: 0 16px 12px;
}
.start,
.bars {
    display: grid;
    gap: 10px;
}
.start p,
.bars p {
    margin: 0;
}
.start ul,
.ask-lines {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 6px;
}
.start li {
    display: flex;
    gap: 10px;
    align-items: center;
    min-height: 30px;
}
.start li > :nth-child(3) {
    margin-inline-start: auto;
}
.start li.done {
    color: var(--ds-text-muted);
}
.start > .set-link {
    justify-self: start;
    font-weight: 400;
}
.bar {
    display: grid;
    gap: 4px;
}
.bar-h {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}
.bar-b {
    position: relative;
    height: 10px;
    border-radius: 5px;
    background: var(--ds-inset-bg);
    overflow: hidden;
}
.bar-f {
    position: absolute;
    inset-block: 0;
    inset-inline-start: 0;
    background: var(--ds-text-secondary);
}
.bar-f.past {
    background: var(--ds-warn-text);
}
.bar-f.full {
    background: var(--ds-danger-text);
}
.bar-m {
    position: absolute;
    inset-block: 0;
    width: 2px;
    background: var(--ds-text-primary);
}
</style>
