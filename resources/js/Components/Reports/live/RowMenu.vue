<script setup lang="ts">
// The ⋯ of a row: the same steps as dragging, for the keyboard and for a tablet (B5-C02, Doc 11 §13).
import { nextTick, ref, useId } from 'vue';

export type MenuItem = { key: string; label: string; glyph?: string; href?: string };
defineProps<{ label: string; items: MenuItem[] }>();
const emit = defineEmits<{ pick: [key: string] }>();

const id = `lf-menu-${useId()}`;
const button = ref<HTMLButtonElement | null>(null);
const list = ref<HTMLElement | null>(null);
const open = ref(false);
const place = ref<Record<string, string>>({});

const stops = (): HTMLElement[] => [
    ...(list.value?.querySelectorAll<HTMLElement>('[role="menuitem"]') ?? []),
];

async function show(): Promise<void> {
    const at = button.value?.getBoundingClientRect();
    if (!at) return;
    const wide = document.documentElement.clientWidth;
    const right = Math.min(Math.max(8, wide - at.right), Math.max(8, wide - 248));
    place.value = {
        right: `${right}px`,
        ...(window.innerHeight - at.bottom > 260
            ? { top: `${at.bottom + 4}px` }
            : { bottom: `${window.innerHeight - at.top + 4}px` }),
    };
    open.value = true;
    await nextTick();
    stops()[0]?.focus();
}
function hide(back = true): void {
    if (!open.value) return;
    open.value = false;
    if (back) button.value?.focus();
}
function move(event: KeyboardEvent, by: number | 'first' | 'last'): void {
    event.preventDefault();
    const all = stops();
    const at = all.indexOf(document.activeElement as HTMLElement);
    const to =
        by === 'first' ? 0 : by === 'last' ? all.length - 1 : (at + by + all.length) % all.length;
    all[to]?.focus();
}
function pick(key: string): void {
    hide();
    emit('pick', key);
}
</script>

<template>
    <span class="lf-menu-wrap">
        <button
            ref="button"
            type="button"
            class="lf-dots"
            aria-haspopup="menu"
            :aria-expanded="open"
            :aria-controls="open ? id : undefined"
            :aria-label="label"
            @click="open ? hide() : show()"
            @keydown.down.prevent="show"
        >
            <span aria-hidden="true">⋯</span>
        </button>
        <Teleport to="body">
            <div v-if="open" class="lf-menu-veil" @click="hide(false)" @wheel="hide(false)"></div>
            <ul
                v-if="open"
                :id="id"
                ref="list"
                class="lf-menu"
                role="menu"
                :aria-label="label"
                :style="place"
                @keydown.esc.stop.prevent="hide()"
                @keydown.tab="hide()"
                @keydown.down="move($event, 1)"
                @keydown.up="move($event, -1)"
                @keydown.home="move($event, 'first')"
                @keydown.end="move($event, 'last')"
            >
                <li v-for="item in items" :key="item.key" role="none">
                    <a
                        v-if="item.href"
                        role="menuitem"
                        tabindex="-1"
                        :href="item.href"
                        :data-testid="`menu-${item.key}`"
                        ><span aria-hidden="true">{{ item.glyph }}</span
                        >{{ item.label }}</a
                    >
                    <button
                        v-else
                        type="button"
                        role="menuitem"
                        tabindex="-1"
                        :data-testid="`menu-${item.key}`"
                        @click="pick(item.key)"
                    >
                        <span aria-hidden="true">{{ item.glyph }}</span
                        >{{ item.label }}
                    </button>
                </li>
            </ul>
        </Teleport>
    </span>
</template>
