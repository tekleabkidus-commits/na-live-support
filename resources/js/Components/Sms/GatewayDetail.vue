<script setup lang="ts">
// Doc 14 §8 — one gateway: what it still needs, its WRITE-ONLY credential (SEC-01), senders, prices (only when the door
// gave them, SEC-06), the report address (shown in the one answer that makes it, ADR 0092), the circuit with its reset,
// and the steps that are asked twice: switch on, switch off, a new address, remove.
import { computed, ref, watch } from 'vue';
import { refusalOf, toFields, type Gateway, type RouteRow } from './gateway';
import { door, tr } from './screens';
import ShownOnce from './ShownOnce.vue';
import SmsDialog from './SmsDialog.vue';

const props = defineProps<{
    t: Record<string, string>;
    gateway: Gateway;
    routes: RouteRow[];
    isDefault: boolean;
    canManage: boolean;
    canEdit: boolean;
    prices: boolean;
}>();
const emit = defineEmits<{ changed: []; edit: []; removed: [] }>();
const s = (k: string): string => props.t[k] ?? '';
const api = computed(() => '/admin/sms/api/gateways/' + props.gateway.id);

const fields = computed(() => toFields(props.gateway.config));
const prefixes = computed(() =>
    props.routes
        .filter(
            (r) =>
                r.active &&
                [r.primary_gateway_id, ...r.fallback_gateway_ids].includes(props.gateway.id),
        )
        .map((r) => r.country_prefix),
);
/** With a field for it, every message carries the address; otherwise somebody gives it to the vendor. */
const carried = computed(
    () => props.gateway.driver === 'smpp_sidecar' || fields.value.callback !== '',
);
const missing = computed(() =>
    [
        props.gateway.has_credential ? '' : s('need_credential'),
        prefixes.value.length > 0 || props.isDefault ? '' : s('need_route'),
        props.prices && fields.value.rates.length === 0 ? s('need_price') : '',
        props.gateway.way_out === 'switched_off' ? s('need_platform_on') : '',
        props.gateway.way_out === 'not_listed' ? s('need_listed') : '',
        props.gateway.active ? '' : s('need_on'),
    ].filter((line) => line !== ''),
);

const credential = ref('');
const circuitReason = ref('');
const error = ref('');
const notice = ref('');
const busy = ref(false);
const asking = ref<'on' | 'off' | 'rotate' | 'remove' | null>(null);
const once = ref<{ key: string; label: string; value: string }[]>([]);
defineExpose({ waits: computed(() => once.value.length > 0) });

watch(
    () => props.gateway.id,
    () => {
        credential.value = circuitReason.value = error.value = notice.value = '';
    },
);

async function call(
    method: 'POST' | 'PATCH' | 'DELETE',
    path: string,
    body?: unknown,
): Promise<Record<string, unknown> | null> {
    if (busy.value) return null;
    busy.value = true;
    error.value = notice.value = '';
    const r = await door(method, api.value + path, body);
    busy.value = false;
    asking.value = null;
    if (!r.ok) {
        error.value = refusalOf(r).detail;
        return null;
    }
    return r.json;
}
async function replaceCredential(): Promise<void> {
    if (!(await call('POST', '/credential', { credential: credential.value }))) return;
    credential.value = '';
    notice.value = s('credential_replaced');
    emit('changed');
}
async function resetCircuit(): Promise<void> {
    if (!(await call('POST', '/circuit/reset', { reason: circuitReason.value }))) return;
    circuitReason.value = '';
    notice.value = s('circuit_was_reset');
    emit('changed');
}
async function confirmed(): Promise<void> {
    const what = asking.value;
    if (what === 'rotate') {
        const given = await call('POST', '/dlr/rotate');
        if (!given) return;
        once.value = ['report_address', 'signing_key', 'stop_address']
            .filter((key) => typeof given[key] === 'string')
            .map((key) => ({ key, label: s(key), value: String(given[key]) }));
    } else if (what === 'remove') {
        if (await call('DELETE', '')) emit('removed');
        return;
    } else {
        if (!(await call('PATCH', '', { active: what === 'on' }))) return;
        notice.value = s(what === 'on' ? 'switched_on' : 'switched_off');
    }
    emit('changed');
}
</script>

<template>
    <div class="sms-card sms-page" data-testid="gateway-detail">
        <div class="sms-row">
            <h2>{{ tr(s('detail_title'), { name: gateway.name }) }}</h2>
            <span
                class="sms-pill"
                :class="gateway.active ? 'ok' : 'warn'"
                data-testid="gateway-active"
                >{{ gateway.active ? s('state_on') : s('state_off') }}</span
            >
            <template v-if="canManage && once.length === 0">
                <button
                    v-if="canEdit"
                    type="button"
                    class="sms-btn"
                    data-testid="gateway-edit"
                    @click="emit('edit')"
                >
                    {{ s('edit') }}
                </button>
                <button
                    type="button"
                    class="sms-btn"
                    data-testid="gateway-switch"
                    @click="asking = gateway.active ? 'off' : 'on'"
                >
                    {{ gateway.active ? s('switch_off') : s('switch_on') }}
                </button>
                <button
                    type="button"
                    class="sms-btn"
                    data-testid="gateway-remove"
                    @click="asking = 'remove'"
                >
                    {{ s('remove') }}
                </button>
            </template>
        </div>
        <p v-if="error" class="sms-error" role="alert" data-testid="gateway-error">
            {{ tr(s('refused_line'), { detail: error }) }}
        </p>
        <p v-if="notice" class="sms-ok" role="status" data-testid="gateway-notice">{{ notice }}</p>

        <div v-if="missing.length" class="bo-warnbox" data-testid="gateway-missing">
            <b>{{ s('need_title') }}</b>
            <ul>
                <li v-for="line in missing" :key="line">{{ line }}</li>
            </ul>
        </div>

        <dl class="sms-dl">
            <dt>
                {{
                    s('circuit_' + gateway.circuit_state.replace('-', '_')) || gateway.circuit_state
                }}
            </dt>
            <dd>
                <form
                    v-if="canManage && gateway.circuit_state !== 'closed'"
                    class="sms-row"
                    @submit.prevent="resetCircuit"
                >
                    <label class="sms-field">
                        <span>{{ s('reset_reason') }}</span>
                        <input v-model="circuitReason" type="text" data-testid="circuit-reason" />
                    </label>
                    <button
                        type="submit"
                        class="sms-btn"
                        :disabled="circuitReason.trim() === ''"
                        data-testid="circuit-reset"
                    >
                        {{ s('reset_circuit') }}
                    </button>
                </form>
                <template v-else-if="gateway.circuit_state === 'closed'">{{
                    s('circuit_closed_note')
                }}</template>
            </dd>
            <dt>{{ s('address') }}</dt>
            <dd dir="ltr">{{ fields.base_url }}</dd>
            <dt>{{ s('sender_rules') }}</dt>
            <dd data-testid="gateway-sender-rules">
                {{ fields.sender_default || gateway.sender_id || s('sender_none') }}
                <div v-for="row in fields.senders" :key="row.prefix">
                    <span dir="ltr">{{ row.prefix }}</span> · {{ row.name }}
                </div>
            </dd>
            <dt>{{ s('served') }}</dt>
            <dd>
                <span dir="ltr">{{ prefixes.join(', ') || '—' }}</span>
                <template v-if="isDefault"> · {{ s('served_default') }}</template>
            </dd>
            <template v-if="prices">
                <dt>{{ s('rate_cards') }}</dt>
                <dd data-testid="gateway-rate-card">
                    <div v-for="row in fields.rates" :key="row.country_prefix">
                        <span dir="ltr">{{ row.country_prefix }}</span> ·
                        {{ row.price_per_segment }} {{ row.currency }} {{ s('rate_amount') }}
                    </div>
                    <template v-if="fields.rates.length === 0">—</template>
                </dd>
            </template>
        </dl>

        <form class="sms-row" data-testid="credential-row" @submit.prevent="replaceCredential">
            <label class="sms-field">
                <span>{{ s('credential') }}</span>
                <input
                    v-model="credential"
                    type="password"
                    autocomplete="new-password"
                    maxlength="512"
                    :disabled="!canManage"
                    data-testid="credential-input"
                />
            </label>
            <button
                type="submit"
                class="sms-btn"
                :disabled="!canManage || credential === ''"
                data-testid="credential-replace"
            >
                {{ gateway.has_credential ? s('credential_replace') : s('credential_save') }}
            </button>
        </form>
        <p v-if="gateway.has_credential" class="sms-muted" data-testid="credential-saved">
            {{ s('credential_saved') }}
        </p>

        <ShownOnce
            v-if="once.length"
            :t="t"
            :title="tr(s('once_title'), { name: gateway.name })"
            :values="once"
            @done="once = []"
        />
        <div v-else class="sms-card sms-page" data-testid="gateway-reports">
            <h3>{{ s('dlr_title') }}</h3>
            <p class="sms-muted" data-testid="dlr-callback">
                {{ carried ? s('dlr_carried') : s('dlr_by_hand') }}
            </p>
            <div>
                <button
                    type="button"
                    class="sms-btn"
                    :disabled="!canManage"
                    data-testid="dlr-rotate"
                    @click="asking = 'rotate'"
                >
                    {{ s('dlr_rotate') }}
                </button>
            </div>
        </div>

        <SmsDialog
            v-if="asking"
            :title="tr(s('ask_' + asking), { name: gateway.name })"
            :confirm="s('ask_' + asking + '_verb')"
            :cancel="s('cancel')"
            :danger="asking === 'remove'"
            :busy="busy"
            @cancel="asking = null"
            @confirm="confirmed"
        >
            <p>{{ s('ask_' + asking + '_body') }}</p>
            <p v-if="asking === 'on' && gateway.way_out === 'switched_off'">
                {{ s('need_platform_on') }}
            </p>
            <p
                v-if="(asking === 'off' || asking === 'remove') && (prefixes.length || isDefault)"
                data-testid="gateway-ask-routes"
            >
                {{
                    tr(s('ask_routes'), {
                        list: [...prefixes, ...(isDefault ? [s('served_default')] : [])].join(', '),
                    })
                }}
            </p>
            <p v-if="asking === 'rotate' && carried">{{ s('ask_rotate_carried') }}</p>
            <p v-else-if="asking === 'rotate'">{{ s('ask_rotate_by_hand') }}</p>
            <p class="sms-muted">{{ s('audited') }}</p>
        </SmsDialog>
    </div>
</template>
