<script setup lang="ts">
// B5-H01: what can stand on a board. A press (or Enter) puts it on the first free place; a drag puts it where it is let go.
import type { Say } from '../shell/words';

defineProps<{
    types: string[];
    live: string[];
    full: boolean;
    max: number;
    /** a layer over the list: it can be closed, and nothing is dragged */
    phone?: boolean;
    say: Say;
}>();
const emit = defineEmits<{
    add: [type: string];
    drag: [type: string, event: PointerEvent];
    close: [];
}>();

let from: { type: string; x: number; y: number; id: number } | null = null;
let dragged = false;

function down(type: string, event: PointerEvent): void {
    dragged = false;
    if (event.button === 0 && event.pointerType !== 'touch')
        from = { type, x: event.clientX, y: event.clientY, id: event.pointerId };
}
function move(event: PointerEvent): void {
    if (!from || Math.hypot(event.clientX - from.x, event.clientY - from.y) < 6) return;
    dragged = true;
    const { type } = from;
    from = null;
    emit('drag', type, event);
}
function press(type: string): void {
    from = null;
    if (!dragged) emit('add', type);
    dragged = false;
}
</script>

<template>
    <section class="rb-palette" :aria-label="say('palette.title')">
        <header v-if="phone" class="rb-palette-h">
            <h2>{{ say('palette.add') }}</h2>
            <button
                type="button"
                class="rp-x"
                :aria-label="say('phone.back')"
                data-testid="palette-close"
                @click="emit('close')"
            >
                <span aria-hidden="true">✕</span>
            </button>
        </header>
        <h2 v-else class="rb-over">{{ say('palette.title') }}</h2>
        <ul>
            <li v-for="type in types" :key="type">
                <button
                    type="button"
                    :disabled="full"
                    :aria-label="say('palette.add_one', { type: say(`type.${type}`) })"
                    :data-testid="`palette-${type}`"
                    @pointerdown="down(type, $event)"
                    @pointermove="move"
                    @pointerup="from = null"
                    @click="press(type)"
                >
                    <span v-if="!phone" class="rb-grip" aria-hidden="true">⠿</span>
                    <span>{{ say(`type.${type}`) }}</span>
                    <span v-if="live.includes(type)" class="rb-live">{{
                        say('palette.live')
                    }}</span>
                </button>
            </li>
        </ul>
        <p class="rb-palette-n">
            {{ full ? say('palette.full', { max }) : say('palette.live_note') }}
        </p>
        <p v-if="!full && !phone" class="rb-hint">{{ say('palette.hint') }}</p>
    </section>
</template>
