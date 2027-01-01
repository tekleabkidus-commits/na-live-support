<script setup lang="ts">
// Everything one entry holds (Doc 17 FR-08): the change, the reason, what else it names, and the
// technical part. The log, a trace and an object's history show the same.
import CopyId from './CopyId.vue';
import FieldDiff from './FieldDiff.vue';
import { copy, objectName, type Copy, type Entry } from './audit';
import { utc } from './auditTime';

const props = defineProps<{ entry: Entry; t: Copy; traceable?: boolean }>();
const emit = defineEmits<{ trace: [id: string]; entry: [id: string] }>();
const l = copy(props.t, 'log');
const c = copy(props.t, 'common');
const kind = (type: string): string => copy(props.t, 'object')(type) || type;
</script>

<template>
    <div class="au-details" data-testid="entry-details">
        <p v-if="entry.flawed" class="au-warn">{{ l('flawed') }}</p>
        <FieldDiff v-if="entry.changes.length" :changes="entry.changes" :t="t" />
        <dl class="au-facts">
            <template v-if="entry.reason">
                <dt>{{ c('reason') }}</dt>
                <dd class="au-reason">{{ entry.reason }}</dd>
            </template>
            <template v-if="entry.related.length">
                <dt>{{ l('related') }}</dt>
                <dd>
                    <ul class="au-inline">
                        <li v-for="object in entry.related" :key="object.type + object.id">
                            {{ kind(object.type) }}
                            <a v-if="object.href" :href="object.href">{{ objectName(object) }}</a
                            ><CopyId v-else :value="objectName(object)" :t="t" />
                        </li>
                    </ul>
                </dd>
            </template>
            <template v-if="entry.corrects">
                <dt>{{ l('corrects') }}</dt>
                <dd><CopyId :value="entry.corrects" :t="t" /></dd>
            </template>
            <template v-for="fact in entry.details" :key="fact.field">
                <dt class="au-mono">{{ fact.field }}</dt>
                <dd>{{ fact.value }}</dd>
            </template>
        </dl>
        <dl class="au-facts technical">
            <dt>{{ l('time') }}</dt>
            <dd class="au-mono">{{ c('utc', { time: utc(entry.at) }) }}</dd>
            <dt>{{ l('action_key') }}</dt>
            <dd class="au-mono">{{ entry.action }}</dd>
            <dt>{{ c('id') }}</dt>
            <dd><CopyId :value="entry.id" :t="t" /></dd>
            <template v-if="entry.object.id">
                <dt>{{ kind(entry.object.type) }}</dt>
                <dd><CopyId :value="entry.object.id" :t="t" /></dd>
            </template>
            <template v-if="entry.ip">
                <dt>{{ l('ip') }}</dt>
                <dd class="au-mono">{{ entry.ip }}</dd>
            </template>
            <template v-if="entry.user_agent">
                <dt>{{ l('browser') }}</dt>
                <dd>{{ entry.user_agent }}</dd>
            </template>
            <template v-if="entry.trace">
                <dt>{{ l('trace') }}</dt>
                <dd>
                    <CopyId :value="entry.trace" :t="t" />
                    <button
                        v-if="traceable"
                        type="button"
                        class="au-link"
                        data-testid="open-trace"
                        @click="emit('trace', entry.trace)"
                    >
                        {{ l('open_trace') }}
                    </button>
                </dd>
            </template>
        </dl>
    </div>
</template>
