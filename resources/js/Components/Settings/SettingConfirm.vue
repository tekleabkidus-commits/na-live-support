<script setup lang="ts">
// B6-S11 J09: what is about to change, old and new, and what it will do, before it is saved.
import AskDialog from './AskDialog.vue';
import type { SettingDesk } from './settingRows';
import { text, type Texts } from './screens';

const props = defineProps<{ desk: SettingDesk; words: Texts; fourEyes: boolean }>();
const { asking, busy, changes, panels, risky, word, say, send } = props.desk;
const w = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.words, path, vars);
</script>

<template>
    <AskDialog
        v-if="asking"
        :title="
            changes.length === 1
                ? w('confirm.title', { label: changes[0]?.label ?? '' })
                : w('confirm.title_many', { count: changes.length })
        "
        :yes="w('confirm.save')"
        :no="w('confirm.cancel')"
        :busy="busy"
        :word="word"
        :word-label="word ? w('confirm.type', { word }) : ''"
        testid="settings-confirm"
        @no="asking = false"
        @yes="send($event.typed)"
    >
        <p v-for="row in changes" :key="row.key">
            {{ w('confirm.change', { label: row.label, old: row.said, new: say(row) }) }}
        </p>
        <template v-for="row in changes" :key="'p' + row.key">
            <ul v-if="panels[row.key]" class="ask-lines">
                <li v-for="(line, i) in panels[row.key]!.lines" :key="i">
                    <span aria-hidden="true">{{
                        line.tone === 'ok' ? '✓' : line.tone === 'warn' ? '!' : '·'
                    }}</span>
                    {{ line.text }}
                </li>
            </ul>
        </template>
        <p class="set-muted">
            {{ fourEyes && risky.length ? w('confirm.four_eyes') : w('confirm.recorded') }}
        </p>
    </AskDialog>
</template>
