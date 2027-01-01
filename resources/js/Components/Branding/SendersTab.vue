<script setup lang="ts">
// Doc 16 SEC-03, EC-11 (B7-S16): three senders and what DNS says about each. The page reports a state and
// offers no way to set one.
import { computed, ref } from 'vue';
import { ask, text, type Texts } from '../Settings/screens';
import type { Editor } from './desk';
import type { Draft, Purpose } from './types';

export interface SenderState {
    state: {
        domain: string;
        state: 'waiting' | 'verified' | 'lapsed';
        checked: string | null;
        since: string | null;
        elsewhere: boolean;
    } | null;
    missing: string;
    records: { kind: string; name: string; value: string }[];
}
export type Senders = Record<Purpose, SenderState> & {
    platform: { name: string; address: string };
};

const props = defineProps<{
    desk: Editor;
    senders: Senders;
    copy: Texts;
    shell: Texts;
    can: boolean;
    purposes: Record<string, string>;
    limits: Record<string, number>;
}>();
const s = (key: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'senders.' + key, vars);
const states = ref(props.senders);
const theme = computed(() => props.desk.draft.theme);
const locked = computed(() => !props.desk.open.value);
const busy = ref(false);
const problem = ref('');
const platform = computed(() => `${states.value.platform.name} <${states.value.platform.address}>`);
const PURPOSES = ['auth', 'notifications', 'reports'] as const;

async function recheck(): Promise<void> {
    busy.value = true;
    await props.desk.flush();
    const r = await ask(props.shell, 'POST', '/admin/settings/branding/senders/check');
    busy.value = false;
    problem.value = r.problem;
    if (!r.ok) return;
    states.value = r.json.senders as Senders;
    props.desk.learn(r.json as unknown as Draft);
}
/** What a reader sees in the inbox, now and not after a publish. */
function seen(purpose: Purpose): string {
    const own = theme.value.senders[purpose];
    const state = states.value[purpose].state;
    const name = own.name || theme.value.product_name;
    if (own.address === '') return `${name} <${states.value.platform.address}>`;
    return state?.state === 'verified' ? `${name} <${own.address}>` : platform.value;
}
</script>

<template>
    <div v-if="can" class="set-acts">
        <button
            type="button"
            class="set-btn"
            :disabled="busy"
            data-testid="dns-recheck"
            @click="recheck"
        >
            {{ s('recheck') }}
        </button>
    </div>
    <p v-if="problem" class="set-bad" role="alert">{{ problem }}</p>
    <section
        v-for="p in PURPOSES"
        :key="p"
        class="set-card pad br-stack"
        :data-testid="'sender-' + p"
    >
        <div>
            <h2>{{ purposes[p] }}</h2>
            <p class="set-muted">{{ s(p + '_help') }}</p>
        </div>
        <div class="br-langs">
            <label>
                <span class="br-lang">{{ s('name') }}</span>
                <input
                    :value="theme.senders[p].name"
                    :placeholder="theme.product_name"
                    maxlength="80"
                    :readonly="locked"
                    @input="
                        desk.set(`senders.${p}.name`, ($event.target as HTMLInputElement).value)
                    "
                />
            </label>
            <label>
                <span class="br-lang">{{ s('address') }}</span>
                <input
                    :value="theme.senders[p].address"
                    type="email"
                    dir="ltr"
                    :placeholder="states.platform.address"
                    :readonly="locked"
                    :data-testid="'sender-address-' + p"
                    @change="
                        desk.set(
                            `senders.${p}.address`,
                            ($event.target as HTMLInputElement).value.trim(),
                        )
                    "
                />
            </label>
        </div>
        <template v-if="theme.senders[p].address && states[p].state">
            <div
                class="br-find"
                :class="{ stop: states[p].state?.state === 'lapsed' }"
                :role="states[p].state?.state === 'lapsed' ? 'alert' : 'status'"
                :data-testid="'sender-state-' + p"
            >
                <b
                    >{{ { verified: '✓', waiting: '◷', lapsed: '⚠' }[states[p].state!.state] }}
                    {{ s(states[p].state!.state) }}</b
                >
                <p>
                    {{
                        s(
                            (states[p].state!.elsewhere ? 'elsewhere' : states[p].state!.state) +
                                '_body',
                            {
                                domain: states[p].state!.domain,
                                missing: states[p].missing,
                                time: states[p].state!.since ?? '',
                                platform,
                            },
                        )
                    }}
                </p>
                <p class="set-muted">
                    {{
                        states[p].state!.checked
                            ? s('checked', { age: states[p].state!.checked ?? '' })
                            : s('never')
                    }}
                </p>
            </div>
            <details v-if="states[p].state?.state !== 'verified'">
                <summary>{{ s('records') }}</summary>
                <p v-if="states[p].records.length === 0" class="set-muted">
                    {{ s('records_none') }}
                </p>
                <div v-else class="br-scroll">
                    <table class="br-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ s('record_kind') }}</th>
                                <th scope="col">{{ s('record_name') }}</th>
                                <th scope="col">{{ s('record_value') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in states[p].records" :key="r.kind + r.name">
                                <th scope="row">{{ r.kind }}</th>
                                <td>
                                    <code>{{ r.name }}</code>
                                </td>
                                <td>
                                    <code>{{ r.value }}</code>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </details>
        </template>
        <p v-else class="set-muted">{{ s('address_empty') }}</p>
        <p class="set-muted">
            {{ s('sees') }}: <b :data-testid="'sender-seen-' + p">{{ seen(p) }}</b>
        </p>
    </section>
    <p class="set-muted">{{ s('no_button') }}</p>
</template>
