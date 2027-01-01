<script setup lang="ts">
// Doc 14 FR-08 / FR-09 / §8 — the routing table as an ordered prefix list: add, change, move, switch off and on again;
// where a number without a route goes; and "test a number" with the exact chain, each gateway's sender and an open circuit.
import { computed, nextTick, ref, watch } from 'vue';
import { refusalOf, type Gateway, type NoMatch, type Overlap, type RouteRow } from './gateway';
import { door, tr } from './screens';

const props = defineProps<{
    t: Record<string, string>;
    gateways: Gateway[];
    routes: RouteRow[];
    overlaps: Overlap[];
    noMatch: NoMatch;
    canManage: boolean;
    canEdit: boolean;
    canSettings: boolean;
}>();
const emit = defineEmits<{ changed: [] }>();
const s = (k: string): string => props.t[k] ?? '';
const api = '/admin/sms/api/routes';

const ordered = computed(() => [...props.routes].sort((a, b) => a.position - b.position));
const error = ref('');
const said = ref('');
const busy = ref(false);

/** A gateway that is switched off or removed still stands in the route, and is skipped. */
function label(id: string): string {
    const g = props.gateways.find((x) => x.id === id);
    if (!g) return s('gateway_removed');
    return g.active ? g.name : tr(s('gateway_is_off'), { name: g.name });
}
async function call(
    method: 'POST' | 'PATCH' | 'PUT',
    path: string,
    body?: unknown,
): Promise<boolean> {
    if (busy.value) return false;
    busy.value = true;
    error.value = said.value = '';
    const r = await door(method, api + path, body);
    busy.value = false;
    if (!r.ok) error.value = refusalOf(r).detail;
    else emit('changed');
    return r.ok;
}
async function move(route: RouteRow, direction: -1 | 1): Promise<void> {
    const ids = ordered.value.map((r) => r.id);
    const i = ids.indexOf(route.id);
    const other = ids[i + direction];
    if (other === undefined) return;
    ids[i + direction] = route.id;
    ids[i] = other;
    await call('POST', '/reorder', { ordered_ids: ids });
}

const draft = ref<{
    id: string | null;
    prefix: string;
    primary: string;
    fallbacks: string[];
    sender: string;
} | null>(null);
const prefixField = ref<HTMLInputElement | null>(null);
async function edit(route: RouteRow | null): Promise<void> {
    const known = (id: string): boolean => props.gateways.some((g) => g.id === id);
    draft.value = {
        id: route?.id ?? null,
        prefix: route?.country_prefix ?? '+251',
        primary: route && known(route.primary_gateway_id) ? route.primary_gateway_id : '',
        fallbacks: route?.fallback_gateway_ids.filter(known) ?? [],
        sender: route?.sender_id_override ?? '',
    };
    error.value = said.value = '';
    await nextTick();
    prefixField.value?.focus();
}
async function save(): Promise<void> {
    const d = draft.value;
    if (!d) return;
    const body = {
        country_prefix: d.prefix.replace(/\s+/g, ''),
        primary_gateway_id: d.primary,
        fallback_gateway_ids: d.fallbacks.filter((id) => id !== ''),
        sender_id_override: d.sender.trim() || null,
    };
    if (await call(d.id ? 'PATCH' : 'POST', d.id ? '/' + d.id : '', body)) {
        draft.value = null;
        said.value = tr(s('route_saved'), { prefix: body.country_prefix });
    }
}

const fallbackGateway = ref(props.noMatch.gateway_id ?? '');
watch(
    () => props.noMatch.gateway_id,
    (id) => (fallbackGateway.value = id ?? ''),
);
async function saveNoMatch(): Promise<void> {
    if (await call('PUT', '/no-match', { gateway_id: fallbackGateway.value || null }))
        said.value = s('no_match_saved');
}

type Hop = {
    gateway_id: string;
    gateway_name: string | null;
    sender_id: string | null;
    circuit_open: boolean;
};
const phone = ref('');
const resolved = ref<{ line: string; hops: string[]; sends: boolean } | null>(null);
async function resolveNumber(): Promise<void> {
    resolved.value = null;
    error.value = '';
    const number = phone.value.replace(/[\s-]+/g, '');
    const r = await door('POST', '/admin/sms/api/gateways/resolve', { phone: number });
    if (!r.ok) {
        error.value = r.status === 422 ? s('resolver_bad_number') : refusalOf(r).detail;
        return;
    }
    const chain = (r.json.chain as Hop[] | undefined) ?? [];
    if (r.json.no_route === true || chain.length === 0) {
        const why = s('resolver_' + String(r.json.reason)) || s('resolver_none');
        resolved.value = { line: tr(why, { phone: number }), hops: [], sends: false };
        return;
    }
    resolved.value = {
        line: tr(s(r.json.reason === 'tenant_default' ? 'resolver_default' : 'resolver_chain'), {
            phone: number,
            prefix: String(r.json.matched_prefix ?? ''),
            chain: chain.map((hop) => hop.gateway_name ?? label(hop.gateway_id)).join(' → '),
        }),
        hops: chain.map((hop) =>
            tr(s(hop.circuit_open ? 'resolver_hop_open' : 'resolver_hop'), {
                name: hop.gateway_name ?? label(hop.gateway_id),
                sender: hop.sender_id ?? s('sender_none'),
            }),
        ),
        sends: chain.some((hop) => !hop.circuit_open),
    };
}
</script>

<template>
    <div class="sms-card sms-page" data-testid="routing-table">
        <div class="sms-row">
            <h2>{{ s('routing_title') }}</h2>
            <button
                v-if="canManage && canEdit && gateways.length && !draft"
                type="button"
                class="sms-btn"
                data-testid="route-add"
                @click="edit(null)"
            >
                {{ s('route_add') }}
            </button>
        </div>
        <p class="sms-muted">{{ s('routing_note') }}</p>
        <p v-if="error" class="sms-error" role="alert" data-testid="routing-error">
            {{ tr(s('refused_line'), { detail: error }) }}
        </p>
        <p v-if="said" class="sms-ok" role="status" data-testid="routing-said">{{ said }}</p>
        <p
            v-for="o in overlaps"
            :key="o.shadowing + o.shadowed"
            class="sms-pill warn"
            data-testid="route-overlap"
        >
            {{ tr(s('overlap_warning'), { a: o.shadowing, b: o.shadowed }) }}
        </p>

        <form
            v-if="draft"
            class="sms-fieldset sms-page"
            novalidate
            data-testid="route-form"
            @submit.prevent="save"
        >
            <h3>{{ draft.id ? s('route_edit_title') : s('route_add') }}</h3>
            <div class="sms-form-grid">
                <label class="sms-field">
                    <span>{{ s('route_prefix') }}</span>
                    <input
                        ref="prefixField"
                        v-model="draft.prefix"
                        type="text"
                        inputmode="tel"
                        dir="ltr"
                        maxlength="16"
                        data-testid="route-prefix"
                    />
                    <small class="sms-muted">{{ s('route_prefix_hint') }}</small>
                </label>
                <label class="sms-field">
                    <span>{{ s('route_gateway') }}</span>
                    <select v-model="draft.primary" data-testid="route-primary">
                        <option value="" disabled>{{ s('route_choose') }}</option>
                        <option v-for="g in gateways" :key="g.id" :value="g.id">
                            {{ label(g.id) }}
                        </option>
                    </select>
                </label>
                <label v-for="(_, i) in draft.fallbacks" :key="i" class="sms-field">
                    <span>{{ tr(s('route_fallback_n'), { n: i + 1 }) }}</span>
                    <select v-model="draft.fallbacks[i]" :data-testid="`route-fallback-${i + 1}`">
                        <option value="">{{ s('route_fallback_none') }}</option>
                        <option v-for="g in gateways" :key="g.id" :value="g.id">
                            {{ label(g.id) }}
                        </option>
                    </select>
                </label>
                <label class="sms-field">
                    <span>{{ s('route_sender') }}</span>
                    <input v-model="draft.sender" type="text" maxlength="20" />
                    <small class="sms-muted">{{ s('route_sender_hint') }}</small>
                </label>
            </div>
            <div class="sms-row">
                <button
                    v-if="draft.fallbacks.length < Math.min(5, gateways.length - 1)"
                    type="button"
                    class="sms-btn"
                    data-testid="route-fallback-add"
                    @click="draft.fallbacks.push('')"
                >
                    {{ s('route_fallback_add') }}
                </button>
                <button
                    type="submit"
                    class="sms-btn sms-btn-primary"
                    :disabled="busy || draft.primary === ''"
                    data-testid="route-save"
                >
                    {{ s('save') }}
                </button>
                <button type="button" class="sms-btn" @click="draft = null">
                    {{ s('cancel') }}
                </button>
            </div>
        </form>

        <p v-if="routes.length === 0" class="sms-muted" data-testid="routes-empty">
            {{ s('routes_empty') }}
        </p>
        <table v-else class="sms-table">
            <thead>
                <tr>
                    <th scope="col">{{ s('route_prefix') }}</th>
                    <th scope="col">{{ s('route_gateway') }}</th>
                    <th scope="col">{{ s('route_fallback') }}</th>
                    <th scope="col">
                        <span class="sr-only">{{ s('route_actions') }}</span>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="r in ordered" :key="r.id" :data-route="r.country_prefix">
                    <th scope="row">
                        <span dir="ltr">{{ r.country_prefix }}</span>
                        <div v-if="r.sender_id_override" class="sms-muted">
                            {{ tr(s('route_sends_as'), { sender: r.sender_id_override }) }}
                        </div>
                    </th>
                    <td>{{ label(r.primary_gateway_id) }}</td>
                    <td>{{ r.fallback_gateway_ids.map(label).join(' → ') || '—' }}</td>
                    <td>
                        <span class="sms-row">
                            <span v-if="!r.active" class="sms-pill">{{ s('inactive') }}</span>
                            <template v-if="canManage">
                                <template v-if="r.active">
                                    <button
                                        type="button"
                                        class="sms-btn"
                                        :aria-label="`${s('route_move_up')} ${r.country_prefix}`"
                                        :disabled="r.id === ordered[0]?.id"
                                        @click="move(r, -1)"
                                    >
                                        ↑
                                    </button>
                                    <button
                                        type="button"
                                        class="sms-btn"
                                        :aria-label="`${s('route_move_down')} ${r.country_prefix}`"
                                        :disabled="r.id === ordered.at(-1)?.id"
                                        @click="move(r, 1)"
                                    >
                                        ↓
                                    </button>
                                </template>
                                <button
                                    v-if="canEdit"
                                    type="button"
                                    class="sms-btn"
                                    :aria-label="`${s('edit')} ${r.country_prefix}`"
                                    data-testid="route-edit"
                                    @click="edit(r)"
                                >
                                    {{ s('edit') }}
                                </button>
                                <button
                                    v-if="r.active"
                                    type="button"
                                    class="sms-btn"
                                    :aria-label="`${s('route_deactivate')} ${r.country_prefix}`"
                                    data-testid="route-off"
                                    @click="call('POST', '/' + r.id + '/deactivate')"
                                >
                                    {{ s('route_deactivate') }}
                                </button>
                                <button
                                    v-else
                                    type="button"
                                    class="sms-btn"
                                    :aria-label="`${s('route_activate')} ${r.country_prefix}`"
                                    data-testid="route-on"
                                    @click="call('PATCH', '/' + r.id, { active: true })"
                                >
                                    {{ s('route_activate') }}
                                </button>
                            </template>
                        </span>
                    </td>
                </tr>
            </tbody>
        </table>

        <form class="sms-row" data-testid="no-match" @submit.prevent="saveNoMatch">
            <label class="sms-field">
                <span>{{ s('no_match') }}</span>
                <select
                    v-model="fallbackGateway"
                    :disabled="!canSettings"
                    data-testid="no-match-gateway"
                >
                    <option value="">{{ s('no_match_skip') }}</option>
                    <option v-for="g in gateways" :key="g.id" :value="g.id">
                        {{ label(g.id) }}
                    </option>
                </select>
            </label>
            <button
                v-if="canSettings"
                type="submit"
                class="sms-btn"
                :disabled="busy || fallbackGateway === (noMatch.gateway_id ?? '')"
                data-testid="no-match-save"
            >
                {{ s('save') }}
            </button>
            <p v-if="noMatch.gateway_id && !noMatch.sends" class="sms-muted">
                {{ s('no_match_off') }}
            </p>
        </form>
    </div>

    <div class="sms-card sms-page" data-testid="resolver">
        <h2>{{ s('resolver_title') }}</h2>
        <form class="sms-row" @submit.prevent="resolveNumber">
            <label class="sms-field">
                <span>{{ s('resolver_phone') }}</span>
                <input
                    v-model="phone"
                    type="text"
                    inputmode="tel"
                    dir="ltr"
                    data-testid="resolver-phone"
                />
            </label>
            <button type="submit" class="sms-btn" data-testid="resolver-run">
                {{ s('resolver_run') }}
            </button>
        </form>
        <p class="sms-muted">{{ s('resolver_note') }}</p>
        <div v-if="resolved" role="status" data-testid="resolver-result">
            <p :class="resolved.sends ? 'sms-ok' : 'sms-error'">{{ resolved.line }}</p>
            <ol v-if="resolved.hops.length">
                <li v-for="hop in resolved.hops" :key="hop">{{ hop }}</li>
            </ol>
        </div>
    </div>
</template>
