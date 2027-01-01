<script setup lang="ts">
// Doc 16 FR-03, AC-02 (B7-S20): every published look, newest first, and the chosen one beside the live
// one as pictures, so that somebody in a hurry sees which one they want.
import { computed, ref } from 'vue';
import { ask, choice, text, type Texts } from '../Settings/screens';
import SurfaceDrawing from './SurfaceDrawing.vue';
import type { Facts, Language, Report, Theme, Tokens, Version } from './types';

export interface Compared {
    version: number;
    report: Report | null;
    facts: Record<string, Facts>;
    tokens: Tokens;
    color: { primary: string };
    email: Theme['email'];
    liveFacts: Record<string, Facts>;
    liveTokens: Tokens;
    liveColor: { primary: string };
    liveEmail: Theme['email'];
    differ: { key: string; label: string; fields: string }[];
    same: string[];
}
const props = defineProps<{
    history: Version[];
    copy: Texts;
    shell: Texts;
    languages: Language[];
    first: string;
    can: boolean;
    wide: boolean;
}>();
const emit = defineEmits<{ back: [Compared, Version] }>();
const h = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'history.' + key, vars);
const seen = ref<Compared | null>(null);
const problem = ref('');
const nobody = computed(() => text(props.copy, 'dialog.nobody'));
const chosen = computed(() => props.history.find((v) => v.version === seen.value?.version));

async function choose(version: number): Promise<void> {
    const r = await ask(props.shell, 'GET', `/admin/settings/branding/versions/${version}`);
    problem.value = r.problem;
    if (r.ok) seen.value = r.json as unknown as Compared;
}
const halves = computed(() =>
    seen.value
        ? [
              {
                  key: 'then',
                  label: h('then', { version: seen.value.version }),
                  look: seen.value.facts[props.first],
                  tokens: seen.value.tokens,
                  color: seen.value.color.primary,
                  email: seen.value.email,
              },
              {
                  key: 'now',
                  label: h('now'),
                  look: seen.value.liveFacts[props.first],
                  tokens: seen.value.liveTokens,
                  color: seen.value.liveColor.primary,
                  email: seen.value.liveEmail,
              },
          ]
        : [],
);
</script>

<template>
    <section v-if="history.length === 1" class="set-card pad" data-testid="history-one">
        <h2>{{ h('one_title') }}</h2>
        <p>{{ h('one_body') }}</p>
        <a class="set-btn" href="/admin/settings/branding">{{ h('one_start') }}</a>
    </section>
    <div v-else class="br-hist">
        <ol class="br-list set-card" data-testid="history-list">
            <li v-for="(v, at) in history" :key="v.version">
                <button
                    type="button"
                    :aria-pressed="seen?.version === v.version"
                    :disabled="at === 0"
                    :data-testid="'version-' + v.version"
                    @click="choose(v.version)"
                >
                    <b>{{ h('version', { version: v.version }) }}</b>
                    <span v-if="at === 0" class="set-chip">{{ h('live') }}</span>
                    <span class="set-muted">{{ v.at }} · {{ v.by ?? nobody }}</span>
                    <span>{{ v.what }}</span>
                </button>
            </li>
        </ol>
        <section class="br-stack">
            <p v-if="problem" class="set-bad" role="alert">{{ problem }}</p>
            <p v-if="!seen" class="set-muted">{{ h('choose') }}</p>
            <template v-else>
                <div class="br-row">
                    <h2>{{ h('beside', { version: seen.version }) }}</h2>
                    <span class="set-chip">{{ choice(h('differ'), seen.differ.length) }}</span>
                    <button
                        v-if="can && wide && chosen"
                        type="button"
                        class="set-btn"
                        data-testid="put-back"
                        @click="emit('back', seen, chosen)"
                    >
                        {{ h('put_back', { version: seen.version }) }}
                    </button>
                </div>
                <article
                    v-for="d in seen.differ"
                    :key="d.key"
                    class="set-card pad"
                    :data-testid="'differ-' + d.key"
                >
                    <h2>{{ d.label }}</h2>
                    <p class="set-muted">{{ d.fields }}</p>
                    <div class="br-two">
                        <figure
                            v-for="half in halves"
                            :key="half.key"
                            :style="{ ...half.tokens.light, fontFamily: half.tokens.font }"
                        >
                            <figcaption class="set-chip">{{ half.label }}</figcaption>
                            <div v-if="half.look" class="br-thumb">
                                <SurfaceDrawing
                                    :surface="d.key"
                                    :look="half.look"
                                    :color="half.color"
                                    :address="half.email.address[first]"
                                    :legal="half.email.legal[first]"
                                    :copy="copy"
                                    :languages="languages"
                                    :language="first"
                                />
                            </div>
                        </figure>
                    </div>
                </article>
                <p v-if="seen.same.length" class="set-muted">
                    {{ h('same', { places: seen.same.join(', ') }) }}
                </p>
            </template>
        </section>
    </div>
    <p class="set-muted">{{ h('rule') }}</p>
</template>
