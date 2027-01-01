<script setup lang="ts">
// Doc 16 §8, §9 (B6-S13 L03): which module needs which, drawn from card to card while somebody points at
// one of them or stands on it with the keyboard. What it needs has one color and an arrow away from it,
// what needs it has the other and an arrow towards it. The same is written in words under the board.
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps<{
    edges: { from: string; to: string }[];
    board: HTMLElement | null;
    near: string;
}>();
interface Line {
    id: string;
    d: string;
    needs: boolean;
}
const lines = ref<Line[]>([]);
const size = ref({ width: 0, height: 0 });

function draw(): void {
    const board = props.board;
    lines.value = [];
    if (!board || props.near === '') return;
    const home = board.getBoundingClientRect();
    size.value = { width: home.width, height: home.height };
    const box = (key: string): DOMRect | undefined =>
        board.querySelector(`[id="${key}"]`)?.getBoundingClientRect();
    for (const e of props.edges.filter((x) => x.from === props.near || x.to === props.near)) {
        const [a, b] = [box(e.from), box(e.to)];
        if (!a || !b) continue;
        // Leaves the one card on the side that faces the other, so the line crosses as little as it can.
        const beside = Math.abs(a.top - b.top) < 10;
        const right = b.left > a.left;
        const down = b.top > a.top;
        const x1 = (beside ? (right ? a.right : a.left) : a.left + a.width / 2) - home.left;
        const y1 = (beside ? a.top + 30 : down ? a.bottom : a.top) - home.top;
        const x2 = (beside ? (right ? b.left : b.right) : b.left + b.width / 2) - home.left;
        const y2 = (beside ? b.top + 30 : down ? b.top : b.bottom) - home.top;
        const bend = beside
            ? `C ${(x1 + x2) / 2} ${y1}, ${(x1 + x2) / 2} ${y2}, `
            : `C ${x1} ${(y1 + y2) / 2}, ${x2} ${(y1 + y2) / 2}, `;
        lines.value.push({
            id: e.from + e.to,
            d: `M ${x1} ${y1} ${bend}${x2} ${y2}`,
            needs: e.from === props.near,
        });
    }
}
watch(
    () => [props.near, props.board],
    () => void nextTick(draw),
);
onMounted(() => window.addEventListener('resize', draw));
onBeforeUnmount(() => window.removeEventListener('resize', draw));
</script>

<template>
    <svg
        v-if="lines.length"
        class="dep"
        :viewBox="`0 0 ${size.width} ${size.height}`"
        aria-hidden="true"
        data-testid="dependency-lines"
    >
        <defs>
            <marker
                v-for="kind in ['needs', 'needed']"
                :id="'dep-' + kind"
                :key="kind"
                viewBox="0 0 8 8"
                refX="7"
                refY="4"
                markerWidth="7"
                markerHeight="7"
                orient="auto"
            >
                <path d="M0 0L8 4L0 8z" :class="'tip-' + kind" />
            </marker>
        </defs>
        <path
            v-for="line in lines"
            :key="line.id"
            :d="line.d"
            :class="line.needs ? 'needs' : 'needed'"
            :marker-end="`url(#dep-${line.needs ? 'needs' : 'needed'})`"
        />
    </svg>
</template>

<style scoped>
.dep {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    overflow: visible;
    pointer-events: none;
}
.needs,
.needed {
    fill: none;
    stroke-width: 2.5;
}
.needs {
    stroke: var(--ds-accent);
}
.needed {
    stroke: var(--ds-warn-text);
    stroke-dasharray: 6 4;
}
.tip-needs {
    fill: var(--ds-accent);
}
.tip-needed {
    fill: var(--ds-warn-text);
}
@media (max-width: 767px) {
    .dep {
        display: none;
    }
}
</style>
