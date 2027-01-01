<script setup lang="ts">
// B5-H15: building on a phone. A 12-column grid at 375 px has columns of 28 px, so the board becomes a list: its order is
// the reading order, the width is set inside each widget. The same data as on the canvas, moved by the same functions.
import { computed } from 'vue';
import type { Say } from '../shell/words';
import { reading } from './layout';
import type { Widget } from './types';

const props = defineProps<{
    widgets: Widget[];
    live: (widget: Widget) => boolean;
    old: (widget: Widget) => boolean;
    wrong: Record<string, unknown[]>;
    title: (widget: Widget) => string;
    say: Say;
}>();
defineEmits<{ select: [id: string]; move: [id: string, direction: -1 | 1]; add: [] }>();

const order = computed(() => reading(props.widgets));
</script>

<template>
    <section class="rb-phone" data-testid="phone-board">
        <p class="rb-phone-h">
            <strong>{{
                order.length === 1
                    ? say('phone.count_one')
                    : say('phone.count', { count: order.length })
            }}</strong>
            <span>{{ say('phone.hint') }}</span>
        </p>
        <ol>
            <li v-for="(widget, i) in order" :key="widget.id" :data-widget="widget.id">
                <button type="button" class="rb-phone-w" @click="$emit('select', widget.id)">
                    <strong>{{ title(widget) }}</strong>
                    <span v-if="old(widget)" class="is-warn"
                        ><span aria-hidden="true">◷</span> {{ say('canvas.retired_short') }}</span
                    >
                    <span v-else
                        >{{ say(`type.${widget.spec.type}`) }} ·
                        {{ say('phone.width', { width: widget.w }) }}</span
                    >
                    <em v-if="wrong[widget.id]?.length" class="rb-error">{{
                        say('inspect.faults')
                    }}</em>
                </button>
                <span v-if="live(widget)" class="rb-live">{{ say('palette.live') }}</span>
                <button
                    type="button"
                    class="rb-move"
                    :disabled="i === 0"
                    :aria-label="say('phone.up', { name: title(widget) })"
                    @click="$emit('move', widget.id, -1)"
                >
                    <span aria-hidden="true">↑</span>
                </button>
                <button
                    type="button"
                    class="rb-move"
                    :disabled="i === order.length - 1"
                    :aria-label="say('phone.down', { name: title(widget) })"
                    @click="$emit('move', widget.id, 1)"
                >
                    <span aria-hidden="true">↓</span>
                </button>
            </li>
        </ol>
        <button
            type="button"
            class="rp-btn rb-phone-a"
            data-testid="phone-add"
            @click="$emit('add')"
        >
            <span aria-hidden="true">＋</span> {{ say('palette.add') }}
        </button>
        <p class="rb-hint">{{ say('phone.note') }}</p>
    </section>
</template>
