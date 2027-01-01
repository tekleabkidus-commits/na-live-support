<script setup lang="ts">
// One file in the drawer and on the page: being made (with how far), ready, failed with its reference, or refused with
// the version the person is entitled to (B5-I05, I06, I12).
import { computed } from 'vue';
import type { Say } from '../shell/words';
import { fileOf, unfinished, type ExportItem } from './exports';

const props = defineProps<{
    item: ExportItem;
    say: Say;
    canExport: boolean;
    busy?: boolean;
    short?: boolean;
    marked?: boolean;
}>();
const emit = defineEmits<{
    retry: [withoutPeople: boolean];
    cancel: [];
    dismiss: [];
    fetched: [];
}>();

const lines = computed(() =>
    [
        ...(props.item.schedule !== null
            ? [props.say('page.sent_by', { name: props.item.schedule })]
            : [props.say('page.asked', { at: props.item.asked })]),
        ...(props.item.size !== null ? [props.item.size] : []),
        ...(props.item.there && props.item.until !== null
            ? [props.say('page.until', { at: props.item.until })]
            : []),
    ].join(' · '),
);
const leftOut = computed(() => props.item.skipped.map((one) => one.title).join(', '));
</script>

<template>
    <article
        class="rx-item"
        :class="{ marked, bad: item.state === 'failed', wrong: item.state === 'refused' }"
        :data-testid="'export-' + item.id"
        :data-state="item.state"
    >
        <template v-if="unfinished(item)">
            <div class="rx-line">
                <span class="rx-name">{{ item.name }}</span>
                <span class="rx-percent">{{ item.progress }}%</span>
                <button
                    v-if="!short && item.mine"
                    type="button"
                    class="rp-btn"
                    :disabled="busy"
                    data-testid="export-cancel"
                    @click="emit('cancel')"
                >
                    {{ say('page.cancel') }}
                </button>
            </div>
            <div
                class="rx-track"
                role="progressbar"
                aria-valuemin="0"
                aria-valuemax="100"
                :aria-valuenow="item.progress"
                :aria-label="say('drawer.progress', { name: item.name, percent: item.progress })"
            >
                <i :style="{ inlineSize: item.progress + '%' }"></i>
            </div>
            <p class="rx-meta">{{ [item.step, item.left].filter(Boolean).join(' · ') }}</p>
        </template>

        <template v-else-if="item.state === 'failed'">
            <h3 class="rx-bad-h">
                <span aria-hidden="true">▲</span>
                {{ say('page.failed_title', { name: item.name }) }}
            </h3>
            <p>{{ item.why }}</p>
            <div class="rx-acts">
                <button
                    v-if="item.may_retry && canExport"
                    type="button"
                    class="rp-btn rx-danger"
                    :disabled="busy"
                    data-testid="export-retry"
                    @click="emit('retry', false)"
                >
                    {{ say('page.try_again') }}
                </button>
                <span class="rx-mono">{{
                    say('page.reference', { reference: item.reference })
                }}</span>
            </div>
        </template>

        <template v-else-if="item.state === 'refused'">
            <h3 class="rx-bad-h">
                <span aria-hidden="true">▲</span> {{ say('page.refused_title') }}
            </h3>
            <p class="rx-what">{{ item.name }}</p>
            <p>{{ item.why }}</p>
            <p v-if="item.without_people && canExport">{{ say('page.without_people_text') }}</p>
            <div class="rx-acts">
                <button
                    v-if="item.without_people && canExport"
                    type="button"
                    class="rp-btn p"
                    :disabled="busy"
                    data-testid="export-without-people"
                    @click="emit('retry', true)"
                >
                    {{ say('page.without_people') }}
                </button>
                <button
                    type="button"
                    class="rp-btn rx-danger"
                    data-testid="export-dismiss"
                    @click="emit('dismiss')"
                >
                    {{ say('page.dismiss') }}
                </button>
                <span class="rx-mono">{{
                    say('page.reference', { reference: item.reference })
                }}</span>
            </div>
        </template>

        <div v-else class="rx-line">
            <div class="rx-grow">
                <span class="rx-name">{{ item.name }}</span>
                <span v-if="item.there" class="rx-badge good"
                    ><span aria-hidden="true">✓</span> {{ say('page.ready') }}</span
                >
                <span v-else class="rx-badge calm">{{
                    say(
                        item.narrowed
                            ? 'page.narrowed'
                            : item.state === 'canceled'
                              ? 'page.canceled'
                              : 'page.gone',
                    )
                }}</span>
                <template v-if="!short">
                    <p class="rx-meta">{{ lines }}</p>
                    <ul v-if="item.chips.length > 0" class="rx-chips small">
                        <li v-for="chip in item.chips" :key="chip">{{ chip }}</li>
                    </ul>
                    <p v-if="leftOut" class="rx-meta">
                        {{ say('page.left_out', { names: leftOut }) }}
                    </p>
                </template>
            </div>
            <a
                v-if="item.there"
                :href="fileOf(item)"
                class="rp-btn"
                data-testid="export-download"
                :aria-label="say('page.download') + ': ' + item.name"
                @click="emit('fetched')"
                >{{ say('page.download') }}</a
            >
            <button
                v-else-if="item.may_retry && canExport"
                type="button"
                class="rp-btn"
                :disabled="busy"
                data-testid="export-again"
                @click="emit('retry', false)"
            >
                {{ say('page.again') }}
            </button>
        </div>
    </article>
</template>
