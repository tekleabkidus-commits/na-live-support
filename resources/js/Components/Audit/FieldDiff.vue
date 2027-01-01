<script setup lang="ts">
// Doc 17 section 9: what a field was and what it became. The words "before" and "after" are
// there for everybody who does not see the two tints.
import { copy, type Change, type Copy } from './audit';

const props = defineProps<{ changes: Change[]; t: Copy }>();
const c = copy(props.t, 'common');

function text(value: string | null, there: boolean): string {
    return !there ? c('not_recorded') : value === null || value === '' ? c('empty_value') : value;
}
</script>

<template>
    <dl class="au-diff" data-testid="field-diff">
        <template v-for="change in changes" :key="change.field">
            <dt class="au-mono">{{ change.field }}</dt>
            <dd>
                <span v-if="change.kept === null || change.old" class="au-old"
                    ><span class="sr-only">{{ c('old') }}: </span><span aria-hidden="true">− </span
                    ><span :class="{ 'au-nothing': !change.old }">{{
                        text(change.old, change.had_old)
                    }}</span></span
                >
                <span v-if="change.kept === null || change.new" class="au-new"
                    ><span class="sr-only">{{ c('new') }}: </span><span aria-hidden="true">+ </span
                    ><span :class="{ 'au-nothing': !change.new }">{{
                        text(change.new, change.has_new)
                    }}</span></span
                >
                <span v-if="change.kept !== null" class="au-muted">{{
                    c('kept', { count: change.kept })
                }}</span>
                <!-- a button, so that the reason for the mask can be reached without a mouse -->
                <details v-if="change.masked" class="au-masked">
                    <summary :aria-label="c('masked_hint')">?</summary>
                    <span>{{ c('masked_hint') }}</span>
                </details>
            </dd>
        </template>
    </dl>
</template>
