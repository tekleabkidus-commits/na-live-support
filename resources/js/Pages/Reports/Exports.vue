<script setup lang="ts">
// Doc 15 FR-16 (B5-I05, I06, I12, I13): the files a person asked for and the reports that were sent to them. What is being
// made moves on by itself; what failed or was refused says why and offers the next step.
import { computed, nextTick, onMounted, ref } from 'vue';
import ReportShell from '../../Components/Reports/shell/ReportShell.vue';
import { DoorError, knock } from '../../Components/Reports/shell/doors';
import { sayer, type Copy } from '../../Components/Reports/shell/words';
import ExportRowItem from '../../Components/Reports/exports/ExportRowItem.vue';
import { useExports, type ExportItem } from '../../Components/Reports/exports/exports';

const props = defineProps<{
    copy: Copy;
    pages: Copy;
    can: Record<string, boolean>;
    exports: ExportItem[];
    days: number;
    shown: number;
    /** the file a mail or the bell points at */
    file: string | null;
}>();
const say = sayer(props.copy);
const { list, lost, put } = useExports(props.exports);
const busy = ref(false);
const wrong = ref('');
const said = ref('');
const hidden = ref<string[]>([]);
const canExport = computed(() => props.can['reports.export'] === true);
const rows = computed(() => list.value.filter((one) => !hidden.value.includes(one.id)));
const missing = computed(
    () => props.file !== null && !props.exports.some((one) => one.id === props.file),
);

onMounted(async () => {
    if (props.file === null || missing.value) return;
    await nextTick();
    document
        .querySelector(`[data-testid="export-${CSS.escape(props.file)}"]`)
        ?.scrollIntoView({ block: 'center' });
});

async function act(path: string, body: unknown, drop?: string): Promise<void> {
    busy.value = true;
    wrong.value = '';
    try {
        const { export: item } = await knock<{ export: ExportItem }>(`/reports/exports/${path}`, {
            method: 'POST',
            body,
        });
        put(item);
        if (drop !== undefined && drop !== item.id) hidden.value.push(drop);
        said.value = `${item.name}: ${item.step ?? say('page.canceled')}`;
    } catch (error) {
        wrong.value =
            error instanceof DoorError && error.message !== ''
                ? error.message
                : say('page.action_failed');
    }
    busy.value = false;
}
</script>

<template>
    <ReportShell :copy="pages" active="exports" :title="say('page.title')">
        <template #sub>{{ say('page.sub', { days }) }}</template>
        <template v-if="can['reports.schedule']" #actions>
            <a href="/reports/schedules" class="rp-btn">{{ say('page.schedules') }}</a>
        </template>
        <p v-if="missing" class="rx-warn" role="status">{{ say('page.not_here') }}</p>
        <p v-if="wrong" class="rx-wrong" role="alert" data-testid="exports-wrong">{{ wrong }}</p>
        <p v-if="lost" class="rx-warn" role="status">{{ say('drawer.lost') }}</p>
        <section
            v-if="rows.length > 0"
            class="rp-card"
            :aria-label="say('page.title')"
            data-testid="exports-list"
        >
            <ExportRowItem
                v-for="one in rows"
                :key="one.id"
                :item="one"
                :say="say"
                :can-export="canExport"
                :busy="busy"
                :marked="one.id === file"
                @retry="(without) => act(`${one.id}/retry`, { without_people: without }, one.id)"
                @cancel="act(`${one.id}/cancel`, {})"
                @dismiss="hidden.push(one.id)"
            />
        </section>
        <div v-else class="rp-card rx-empty" data-testid="exports-empty">
            <h2>{{ say('page.empty') }}</h2>
            <p>{{ say('page.empty_text') }}</p>
            <a href="/reports" class="rp-btn p">{{ say('page.open_reports') }}</a>
        </div>
        <p v-if="list.length >= shown" class="rx-note">{{ say('page.shown', { count: shown }) }}</p>
        <p class="sr-only" aria-live="polite">{{ said }}</p>
    </ReportShell>
</template>
