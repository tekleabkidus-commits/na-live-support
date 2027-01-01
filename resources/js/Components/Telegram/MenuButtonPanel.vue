<script setup lang="ts">
// E02 — the selected button, under the builder and not in a dialog: choosing what it opens is
// part of writing the label. FR-27's five targets; only what is published can be chosen.
import { computed } from 'vue';
import { KINDS, kindOf, optionOf, type Kind, type MenuButton, type Options } from './menu';
import { fill } from './designer';

const props = defineProps<{
    button: MenuButton;
    options: Options;
    maxLabel: number;
    language: 'en' | 'am';
    t: Record<string, string>;
}>();
const emit = defineEmits<{ change: [part: Partial<MenuButton>]; remove: [] }>();

const kind = computed(() => kindOf(props.button.target));
const gone = computed(
    () =>
        (kind.value === 'kb_flow' || kind.value === 'form') &&
        !!props.button.target?.ref &&
        optionOf(props.button.target, props.options) === null,
);
const field = {
    borderColor: 'var(--ds-border-strong)',
    background: 'var(--ds-panel-bg)',
    color: 'var(--ds-text-primary)',
};

function choose(next: Kind): void {
    if (next === kind.value) return;
    emit('change', { target: { type: next === 'kb_flow' ? 'kb_category' : next, ref: null } });
}
const picked = computed({
    get: () =>
        props.button.target?.ref ? `${props.button.target.type}|${props.button.target.ref}` : '',
    set: (value: string) => {
        const [type, ref] = value.split('|');
        if (type && ref) emit('change', { target: { type, ref } });
    },
});
const typed = (e: Event): string => (e.target as HTMLInputElement).value;
const name = (option: { name: string; name_am: string | null }): string =>
    props.language === 'am' ? (option.name_am ?? option.name) : option.name;
</script>

<template>
    <div
        data-frame="E02"
        class="mt-4 rounded-lg border p-3"
        :style="{ borderColor: 'var(--ds-border-strong)', background: 'var(--ds-panel-bg)' }"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-xs font-semibold" :style="{ color: 'var(--ds-text-secondary)' }">
                {{ t.selected_button }}{{ button.label ? ` · ${button.label}` : '' }}
            </h3>
            <button
                type="button"
                data-action="remove-button"
                class="min-h-[44px] rounded-lg border px-3 text-xs font-medium"
                :style="{
                    borderColor: 'var(--ds-danger-border)',
                    color: 'var(--ds-danger-text)',
                }"
                @click="emit('remove')"
            >
                {{ t.remove_button }}
            </button>
        </div>
        <div class="mt-2 grid grid-cols-2 gap-3 text-xs">
            <label class="block font-medium">
                {{ t.label_en }}
                <input
                    :value="button.label"
                    lang="en"
                    :maxlength="maxLabel"
                    data-testid="label-en"
                    aria-describedby="menu-label-help"
                    class="mt-1 min-h-[44px] w-full rounded-lg border px-3 text-sm font-normal"
                    :style="field"
                    @input="emit('change', { label: typed($event) })"
                />
            </label>
            <label class="block font-medium">
                {{ t.label_am }}
                <input
                    :value="button.label_am ?? ''"
                    lang="am"
                    :maxlength="maxLabel"
                    data-testid="label-am"
                    aria-describedby="menu-label-help"
                    class="mt-1 min-h-[44px] w-full rounded-lg border px-3 text-sm font-normal"
                    :style="field"
                    @input="emit('change', { label_am: typed($event) })"
                />
            </label>
        </div>
        <p
            id="menu-label-help"
            class="mt-1 text-[11px]"
            :style="{ color: 'var(--ds-text-secondary)' }"
        >
            {{ fill(t.label_help, { max: maxLabel }) }}
        </p>

        <p id="menu-kind" class="mt-3 text-xs font-medium">{{ t.what_it_does }}</p>
        <div role="group" aria-labelledby="menu-kind" class="mt-1 flex flex-wrap gap-1.5">
            <button
                v-for="k in KINDS"
                :key="k"
                type="button"
                :aria-pressed="kind === k"
                :data-kind="k"
                class="min-h-[44px] rounded-full border px-3 text-xs font-medium"
                :style="
                    kind === k
                        ? {
                              background: 'var(--ds-accent)',
                              color: 'var(--ds-accent-contrast)',
                              borderColor: 'var(--ds-accent)',
                          }
                        : {
                              borderColor: 'var(--ds-border-strong)',
                              color: 'var(--ds-text-secondary)',
                          }
                "
                @click="choose(k)"
            >
                {{ t[`target_${k}`] }}
            </button>
        </div>

        <div v-if="kind === 'kb_flow'" class="mt-3 text-xs">
            <p v-if="!options.kb_category.length" :style="{ color: 'var(--ds-warn-text)' }">
                {{ t.kb_none }}
            </p>
            <label v-else class="block font-medium">
                {{ t.kb_label }}
                <select
                    v-model="picked"
                    data-testid="target-kb"
                    class="mt-1 min-h-[44px] w-full rounded-lg border px-3 text-sm font-normal"
                    :style="field"
                >
                    <option value="" disabled>{{ t.kb_choose }}</option>
                    <option v-if="gone" :value="picked" disabled>{{ t.gone }}</option>
                    <optgroup :label="t.kb_topics">
                        <option
                            v-for="o in options.kb_category"
                            :key="o.ref"
                            :value="`kb_category|${o.ref}`"
                        >
                            {{ name(o) }}
                        </option>
                    </optgroup>
                    <optgroup :label="t.kb_articles">
                        <option
                            v-for="o in options.kb_article"
                            :key="o.ref"
                            :value="`kb_article|${o.ref}`"
                        >
                            {{ name(o) }}
                        </option>
                    </optgroup>
                </select>
            </label>
        </div>
        <div v-else-if="kind === 'form'" class="mt-3 text-xs">
            <p v-if="!options.form.length" :style="{ color: 'var(--ds-warn-text)' }">
                {{ t.form_none }}
            </p>
            <label v-else class="block font-medium">
                {{ t.form_label }}
                <select
                    v-model="picked"
                    data-testid="target-form"
                    class="mt-1 min-h-[44px] w-full rounded-lg border px-3 text-sm font-normal"
                    :style="field"
                >
                    <option value="" disabled>{{ t.form_choose }}</option>
                    <option v-if="gone" :value="picked" disabled>{{ t.gone }}</option>
                    <option v-for="o in options.form" :key="o.ref" :value="`form|${o.ref}`">
                        {{ o.name }}
                    </option>
                </select>
            </label>
        </div>
        <label v-else-if="kind === 'url'" class="mt-3 block text-xs font-medium">
            {{ t.url_label }}
            <input
                :value="button.target?.ref ?? ''"
                type="url"
                inputmode="url"
                data-testid="target-url"
                aria-describedby="menu-url-help"
                class="mt-1 min-h-[44px] w-full rounded-lg border px-3 text-sm font-normal"
                :style="field"
                @input="emit('change', { target: { type: 'url', ref: typed($event).trim() } })"
            />
            <span
                id="menu-url-help"
                class="mt-1 block font-normal"
                :style="{ color: 'var(--ds-text-secondary)' }"
                >{{ t.url_help }}</span
            >
        </label>
        <p v-else-if="kind" class="mt-3 text-xs" :style="{ color: 'var(--ds-text-secondary)' }">
            {{ kind === 'ai_chat' ? t.target_ai_help : t.target_human_help }}
        </p>
    </div>
</template>
