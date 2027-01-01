<script setup lang="ts">
// Doc 16 FR-02 (B7-S17 Q03): each email in each language, drawn by the server from the draft, small.
import { onMounted, ref } from 'vue';
import { ask, type Texts } from '../Settings/screens';
import type { Email } from './EmailsTab.vue';
import MailFrame from './MailFrame.vue';
import type { Language } from './types';

const props = defineProps<{
    emails: Email[];
    languages: Language[];
    shell: Texts;
    broken: string;
}>();
interface Small {
    id: string;
    name: string;
    language: Language;
    html: string | null;
    done: boolean;
}
const all = ref<Small[]>(
    props.emails.flatMap((e) =>
        props.languages.map((language) => ({
            id: e.key,
            name: e.name,
            language,
            html: null,
            done: false,
        })),
    ),
);
onMounted(() => {
    for (const one of all.value) {
        void ask(
            props.shell,
            'GET',
            `/admin/settings/branding/emails/${one.id}?language=${one.language.code}`,
        ).then((r) => {
            one.html = r.ok ? (r.json.html as string | null) : null;
            one.done = true;
        });
    }
});
</script>

<template>
    <ul class="br-mailwall" data-testid="email-wall">
        <li v-for="one in all" :key="one.id + one.language.code">
            <div class="br-thumb" :aria-busy="!one.done">
                <div v-if="one.html" class="shrink">
                    <MailFrame :html="one.html" :title="one.name" :lang="one.language.code" />
                </div>
                <div v-else-if="one.done" class="br-count">⚠ {{ broken }}</div>
                <div v-else class="set-skel" />
            </div>
            <b>{{ one.name }}</b> <span class="set-muted">{{ one.language.name }}</span>
        </li>
    </ul>
</template>
