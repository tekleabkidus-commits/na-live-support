<script setup lang="ts">
// Doc 14 §8 / FR-06…FR-11 ([B14-batch]) — the gateways screen: a card per gateway (health, driver, the last minute
// against its limit, today by the hour, the cost of the month), the gateway behind the card, the form that adds or
// changes one, and the routing table with "test a number". Every change rides the JSON doors.
import { computed, nextTick, ref } from 'vue';
import GatewayDetail from '../../../Components/Sms/GatewayDetail.vue';
import GatewayForm from '../../../Components/Sms/GatewayForm.vue';
import RoutingPanel from '../../../Components/Sms/RoutingPanel.vue';
import SmsScreen from '../../../Components/Sms/SmsScreen.vue';
import type {
    Figures,
    Gateway,
    NoMatch,
    Overlap,
    Preset,
    RouteRow,
} from '../../../Components/Sms/gateway';
import { door, section, shared, tr, type ScreensCopy } from '../../../Components/Sms/screens';

type Doors = { gateways: Gateway[]; routes: RouteRow[]; overlaps: Overlap[]; no_match: NoMatch };
const props = defineProps<{
    copy: ScreensCopy;
    can: Record<string, boolean>;
    doors: Doors;
    figures: Record<string, Figures>;
    presets: Record<string, Preset>;
    dlr_words: string[];
}>();

const t: Record<string, string> = {
    ...Object.fromEntries(
        ['cancel', 'inactive', 'refused_line'].map((k) => [k, shared(props.copy, k)]),
    ),
    ...section(props.copy, 'gateways'),
};
const s = (k: string): string => t[k] ?? '';
const canManage = computed(() => props.can['sms.gateways.manage'] === true);
const prices = computed(() => props.can['reports.view'] === true);
const canEdit = ref(window.innerWidth >= 1024); // the long forms need the width; switches and the circuit do not

const doors = ref<Doors>(props.doors);
const openId = ref<string | null>(null);
const open = computed(() => doors.value.gateways.find((g) => g.id === openId.value) ?? null);
const form = ref<'add' | 'edit' | null>(null);
const said = ref('');
const detail = ref<HTMLElement | null>(null);
const behind = ref<{ waits: boolean } | null>(null);
const smsOn = computed(() => doors.value.gateways.some((g) => g.active && g.has_credential));

function healthKind(h: string): 'ok' | 'warn' | 'bad' {
    return h === 'healthy' ? 'ok' : h === 'degraded' ? 'warn' : 'bad';
}
function money(amount: string): string {
    return Number(amount).toLocaleString(document.documentElement.lang || undefined, {
        maximumFractionDigits: 2,
    });
}
function share(n: number, of: number): string {
    return (of > 0 ? Math.min(100, Math.round((n / of) * 100)) : 0) + '%';
}
async function refresh(): Promise<void> {
    const r = await door('GET', '/admin/sms/api/gateways');
    if (r.ok) doors.value = r.json as unknown as Doors;
}
async function show(id: string): Promise<void> {
    // An address that is shown once is not pushed away by a click on another card.
    if (behind.value?.waits) return detail.value?.scrollIntoView();
    form.value = null;
    said.value = '';
    openId.value = id;
    await nextTick();
    detail.value?.focus();
}
async function saved(id: string): Promise<void> {
    const added = form.value === 'add';
    await refresh();
    await show(id);
    said.value = s(added ? 'added' : 'changed');
}
async function removed(): Promise<void> {
    const name = open.value?.name ?? '';
    openId.value = null;
    await refresh();
    said.value = tr(s('removed'), { name });
}
</script>

<template>
    <SmsScreen :copy="copy" active="sms" :title="s('title')" :read-note="s('read_note')">
        <div class="sms-page sms-gw" data-testid="sms-gateways">
            <p v-if="!smsOn" class="bo-warnbox" data-testid="sms-is-off">
                <b>{{ s('off_title') }}</b> {{ s('off_note') }}
            </p>
            <div v-if="canManage && canEdit && form !== 'add'">
                <button
                    type="button"
                    class="sms-btn sms-btn-primary"
                    data-testid="gateway-add"
                    @click="form = 'add'"
                >
                    {{ s('add') }}
                </button>
            </div>
            <p v-if="said" class="sms-ok" role="status" data-testid="gateway-said">{{ said }}</p>

            <GatewayForm
                v-if="form === 'add'"
                key="add"
                :t="t"
                :gateway="null"
                :presets="presets"
                :dlr-words="dlr_words"
                :prices="prices"
                @saved="saved"
                @cancel="form = null"
            />

            <div v-if="doors.gateways.length === 0" class="sms-card bo-empty">
                <b data-testid="gateways-empty">{{ s('empty') }}</b>
                <span>{{ s('empty_note') }}</span>
            </div>
            <div v-else class="sms-grid-cards" data-testid="gateway-cards">
                <button
                    v-for="g in doors.gateways"
                    :key="g.id"
                    type="button"
                    class="sms-card sms-page sms-gateway"
                    :aria-expanded="openId === g.id"
                    :data-testid="`gateway-card-${g.name}`"
                    @click="show(g.id)"
                >
                    <span class="sms-row">
                        <strong>{{ g.name }}</strong>
                        <span
                            class="sms-pill"
                            :class="healthKind(g.health)"
                            :data-health="g.health"
                            >{{ s('health_' + g.health) || g.health }}</span
                        >
                        <span class="sms-pill">{{
                            g.driver === 'smpp_sidecar' ? s('driver_smpp') : s('driver_http')
                        }}</span>
                        <span v-if="!g.active" class="sms-pill warn">{{ s('state_off') }}</span>
                    </span>
                    <span v-if="g.throughput_per_second" class="sms-muted">
                        {{
                            tr(s('last_minute'), {
                                n: figures[g.id]?.last_minute ?? 0,
                                limit: g.throughput_per_second * 60,
                            })
                        }}
                        <span class="sms-gauge" aria-hidden="true"
                            ><span
                                :style="{
                                    inlineSize: share(
                                        figures[g.id]?.last_minute ?? 0,
                                        g.throughput_per_second * 60,
                                    ),
                                }"
                        /></span>
                    </span>
                    <span class="sms-muted">
                        {{
                            tr(s('today_line'), {
                                sent: figures[g.id]?.sent ?? 0,
                                delivered: figures[g.id]?.delivered ?? 0,
                                failed: figures[g.id]?.failed ?? 0,
                            })
                        }}
                        <span v-if="figures[g.id]?.sent" class="sms-spark" aria-hidden="true"
                            ><span
                                v-for="(n, hour) in figures[g.id]?.hours"
                                :key="hour"
                                :style="{ blockSize: share(n, Math.max(...figures[g.id]!.hours)) }"
                        /></span>
                    </span>
                    <span v-for="c in figures[g.id]?.cost" :key="c.currency" class="sms-muted">{{
                        tr(s('cost_to_date'), { amount: money(c.amount), currency: c.currency })
                    }}</span>
                </button>
            </div>

            <div v-if="open" ref="detail" class="sms-focus" tabindex="-1">
                <GatewayForm
                    v-if="form === 'edit'"
                    :key="open.id"
                    :t="t"
                    :gateway="open"
                    :presets="presets"
                    :dlr-words="dlr_words"
                    :prices="prices"
                    @saved="saved"
                    @cancel="form = null"
                />
                <GatewayDetail
                    v-else
                    ref="behind"
                    :t="t"
                    :gateway="open"
                    :routes="doors.routes"
                    :is-default="doors.no_match.gateway_id === open.id"
                    :can-manage="canManage"
                    :can-edit="canEdit"
                    :prices="prices"
                    @changed="refresh"
                    @edit="form = 'edit'"
                    @removed="removed"
                />
            </div>

            <RoutingPanel
                :t="t"
                :gateways="doors.gateways"
                :routes="doors.routes"
                :overlaps="doors.overlaps"
                :no-match="doors.no_match"
                :can-manage="canManage"
                :can-edit="canEdit"
                :can-settings="can['settings.edit'] === true"
                @changed="refresh"
            />
        </div>
    </SmsScreen>
</template>

<style>
.sms-gateway {
    text-align: start;
    font-family: inherit;
    cursor: pointer;
    align-content: start;
}
.sms-gateway[aria-expanded='true'] {
    border-color: var(--ds-accent);
}
.sms-gateway:focus-visible,
.sms-focus:focus-visible,
.sms-once:focus-visible,
.sms-gw .bo-dlg:focus-visible,
.sms-in:focus-visible {
    outline: 3px solid var(--ds-focus-ring);
    outline-offset: 1px;
}
.sms-gw h2,
.sms-gw h3 {
    margin: 0;
    font-size: 14px;
    font-weight: 600;
}
.sms-gw ul,
.sms-gw ol {
    margin: 4px 0 0;
    padding-inline-start: 18px;
}
.sms-form-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
    gap: 12px;
    align-items: start;
}
.sms-fieldset {
    display: grid;
    gap: 10px;
    margin: 0;
    padding: 12px 14px;
    border: 1px solid var(--ds-border);
    border-radius: 8px;
}
details.sms-fieldset > * + * {
    margin-block-start: 10px;
}
.sms-fieldset legend,
.sms-fieldset summary {
    font-weight: 600;
    color: var(--ds-text-label);
}
.sms-fieldset summary {
    cursor: pointer;
}
.sms-in {
    min-height: 36px;
    padding: 6px 10px;
    border: 1px solid var(--ds-border);
    border-radius: 8px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font: inherit;
}
.sms-field [aria-invalid='true'] {
    border-color: var(--ds-danger-border);
}
.sms-prefix {
    inline-size: 12ch;
}
.sms-currency {
    inline-size: 8ch;
    text-transform: uppercase;
}
.sms-short {
    max-inline-size: 260px;
}
.sms-btn-danger {
    border-color: var(--ds-danger-border);
    color: var(--ds-danger-text);
}
.sms-gauge {
    display: block;
    block-size: 4px;
    margin-block-start: 4px;
    border-radius: 999px;
    background: var(--ds-inset-bg);
    overflow: hidden;
}
.sms-gauge > span {
    display: block;
    block-size: 100%;
    background: var(--ds-accent);
}
.sms-spark {
    display: flex;
    align-items: flex-end;
    gap: 2px;
    block-size: 24px;
    margin-block-start: 4px;
}
.sms-spark > span {
    flex: 1;
    min-block-size: 1px;
    background: var(--ds-accent);
}
.sms-code {
    padding: 8px 10px;
    border: 1px solid var(--ds-border);
    border-radius: 6px;
    background: var(--ds-inset-bg);
    font-family: ui-monospace, monospace;
    overflow-wrap: anywhere;
    user-select: all;
}
.sms-gw .bo-dlg .db p {
    margin: 0;
}
</style>
