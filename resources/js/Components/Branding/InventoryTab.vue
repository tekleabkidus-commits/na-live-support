<script setup lang="ts">
// Doc 16 FR-02 (B7-S17): where does the look show? Each tile is the surface itself, small and drawn from
// the draft. Those that another page owns open that page.
import { computed } from 'vue';
import { choice, text, type Texts } from '../Settings/screens';
import ChromeMock from './ChromeMock.vue';
import FooterMock from './FooterMock.vue';
import LoginMock from './LoginMock.vue';
import TileBox from './TileBox.vue';
import type { Draft, Language } from './types';

export interface Tile {
    key: string;
    label: string;
    owner: string;
    href: string | null;
    tab: string | null;
    gap: { text: string; stops: boolean } | null;
    off: boolean;
    note: string;
}
const props = defineProps<{
    draft: Draft;
    tiles: Tile[];
    copy: Texts;
    languages: Language[];
    first: string;
}>();
const n = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'inventory.' + key, vars);
const look = computed(() => props.draft.facts[props.first]);
const style = computed(() => ({
    ...props.draft.tokens.light,
    fontFamily: props.draft.tokens.font,
}));
const gaps = computed(() => props.tiles.filter((t) => t.gap !== null).length);
const here = computed(() => props.tiles.filter((t) => t.tab !== null).length);
const hrefOf = (t: Tile): string | null =>
    t.tab === null ? t.href : '/admin/settings/branding/' + t.tab;
const m = (key: string): string => text(props.copy, 'mock.' + key);
</script>

<template>
    <p class="set-chip" data-testid="inventory-sum">
        {{ gaps ? '◈ ' + choice(n('gaps'), gaps) : '✓ ' + n('all_complete') }}
    </p>
    <div class="br-wall">
        <article v-for="t in tiles" :key="t.key" class="br-tile" :data-testid="'tile-' + t.key">
            <div v-if="look" class="br-thumb" :style="style" aria-hidden="true">
                <TileBox :broken="n('broken')">
                    <div v-if="t.key === 'login'" class="shrink">
                        <LoginMock
                            :look="look"
                            :copy="copy"
                            :language="first"
                            :languages="languages"
                        />
                    </div>
                    <ChromeMock v-else-if="t.key === 'chrome'" small :look="look" :copy="copy" />
                    <FooterMock
                        v-else-if="t.key === 'emails'"
                        :look="look"
                        :address="draft.theme.email.address[first] ?? ''"
                        :legal="draft.theme.email.legal[first] ?? ''"
                        :color="draft.theme.colors.primary"
                    />
                    <div v-else-if="t.key === 'errors'" class="br-404">
                        <b>404</b><span>{{ m('not_found') }}</span
                        ><span class="btn">{{ m('back') }}</span>
                    </div>
                    <div v-else-if="t.key === 'widget'" class="br-chat"><i>●●●</i></div>
                    <div v-else-if="t.key === 'assistant'" class="br-ai">
                        ✦ {{ m('assistant') }}
                    </div>
                    <div v-else-if="t.key === 'documents'" class="br-doc">
                        <b>{{ look.product }}</b
                        ><i /><i /><i /><small>{{ look.copyright }}</small>
                    </div>
                    <div v-else class="br-count">{{ t.note }}</div>
                </TileBox>
            </div>
            <h2>{{ t.label }}</h2>
            <p class="set-muted">
                {{ t.owner }}<template v-if="t.key === 'widget' && t.note">. {{ t.note }}</template>
            </p>
            <p v-if="t.off" class="set-chip">{{ n('off') }}</p>
            <p v-else-if="t.gap" class="br-warn">
                {{ t.gap.text }}: {{ n(t.gap.stops ? 'stops' : 'warns') }}
            </p>
            <p v-else-if="t.tab" class="set-chip">✓ {{ n('complete') }}</p>
            <a
                v-if="hrefOf(t)"
                class="set-link"
                :href="hrefOf(t)!"
                :aria-label="n('open') + ': ' + t.label"
                >{{ n('open') }}{{ t.tab ? '' : ' ↗' }}</a
            >
        </article>
    </div>
    <p class="set-muted">{{ n('note', { here }) }}</p>
</template>
