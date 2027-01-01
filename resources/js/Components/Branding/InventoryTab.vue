<script setup lang="ts">
// Doc 16 FR-02 (B7-S17): where does the look show? Each tile is the surface itself, small and drawn from
// the draft. Those that another page owns open that page.
import { computed, ref } from 'vue';
import { choice, text, type Texts } from '../Settings/screens';
import EmailWall from './EmailWall.vue';
import type { Email } from './EmailsTab.vue';
import SurfaceDrawing from './SurfaceDrawing.vue';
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
    emails: Email[];
    shell: Texts;
}>();
/** The one tile that is drawn large; for the emails, every one of them in every language (B7-S17 Q03). */
const near = ref('');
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
</script>

<template>
    <p class="set-chip" data-testid="inventory-sum">
        {{ gaps ? '◈ ' + choice(n('gaps'), gaps) : '✓ ' + n('all_complete') }}
    </p>
    <div class="br-wall">
        <article
            v-for="t in tiles"
            :key="t.key"
            class="br-tile"
            :class="{ near: near === t.key }"
            :data-testid="'tile-' + t.key"
        >
            <div
                v-if="look && !(near === 'emails' && t.key === 'emails')"
                class="br-thumb"
                :class="{ near: near === t.key }"
                :style="style"
                aria-hidden="true"
            >
                <TileBox :broken="n('broken')">
                    <SurfaceDrawing
                        :surface="t.key"
                        :look="look"
                        :color="draft.theme.colors.primary"
                        :address="draft.theme.email.address[first]"
                        :legal="draft.theme.email.legal[first]"
                        :note="t.note"
                        :copy="copy"
                        :languages="languages"
                        :language="first"
                    />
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
            <EmailWall
                v-if="near === t.key && t.key === 'emails'"
                :emails="emails"
                :languages="languages"
                :shell="shell"
                :broken="n('broken')"
            />
            <button
                v-if="look"
                type="button"
                class="set-link"
                :aria-expanded="near === t.key"
                :aria-label="n(near === t.key ? 'smaller' : 'closer') + ': ' + t.label"
                :data-testid="'closer-' + t.key"
                @click="near = near === t.key ? '' : t.key"
            >
                {{ n(near === t.key ? 'smaller' : 'closer') }}
            </button>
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
