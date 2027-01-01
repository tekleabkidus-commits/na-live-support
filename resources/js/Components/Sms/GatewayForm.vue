<script setup lang="ts">
// Doc 14 FR-07 / §8 / SEC-01 — add a gateway, or change one. A new one is added switched off; switching it on is its own
// step on the gateway itself. The credential enters here once and never comes back; the technical fields of a vendor we
// know are filled in already and stay folded.
import { computed, nextTick, onMounted, ref } from 'vue';
import { refusalOf, toConfig, toFields, type Gateway, type Preset } from './gateway';
import { door, tr } from './screens';

const props = defineProps<{
    t: Record<string, string>;
    gateway: Gateway | null;
    presets: Record<string, Preset>;
    dlrWords: string[];
    prices: boolean;
}>();
const emit = defineEmits<{ saved: [id: string]; cancel: [] }>();
const s = (k: string): string => props.t[k] ?? '';
const SIDECAR = 'smpp_sidecar';

const kind = ref(props.gateway ? '' : (Object.keys(props.presets)[0] ?? 'own'));
const base = computed<Record<string, unknown>>(
    () => props.gateway?.config ?? props.presets[kind.value]?.config ?? {},
);
const driver = computed<Gateway['driver']>(
    () => props.gateway?.driver ?? (kind.value === SIDECAR ? SIDECAR : 'http_generic'),
);
const name = ref(props.gateway?.name ?? props.presets[kind.value]?.name ?? '');
const f = ref(toFields(base.value));
const credential = ref('');
const signs = ref(false);
const technical = ref(kind.value === 'own');
const refused = ref<{ field: string; detail: string } | null>(null);
const busy = ref(false);
const form = ref<HTMLElement | null>(null);

function choose(): void {
    name.value = props.presets[kind.value]?.name ?? '';
    f.value = toFields(base.value);
    technical.value = kind.value === 'own';
    refused.value = null;
}
/** What is wrong with this field, said beside it. */
function wrong(field: string): string | undefined {
    return refused.value?.field === field ? s('bad_' + field.replace(/\./g, '_')) : undefined;
}
const general = computed(() =>
    refused.value && !wrong(refused.value.field) ? refused.value.detail : '',
);
async function save(): Promise<void> {
    if (busy.value) return;
    busy.value = true;
    refused.value = null;
    const config = toConfig(base.value, f.value, driver.value, props.prices || !props.gateway);
    const r = props.gateway
        ? await door('PATCH', '/admin/sms/api/gateways/' + props.gateway.id, {
              name: name.value.trim(),
              config,
          })
        : await door('POST', '/admin/sms/api/gateways', {
              name: name.value.trim(),
              driver: driver.value,
              config,
              credential: credential.value || null,
              signing_dlr: signs.value && driver.value === 'http_generic',
              active: false,
          });
    busy.value = false;
    if (!r.ok) {
        refused.value = refusalOf(r);
        if (/^(send|dlr)\./.test(refused.value.field)) technical.value = true;
        await nextTick();
        form.value?.querySelector<HTMLElement>('[aria-invalid="true"], [role="alert"]')?.focus();
        return;
    }
    credential.value = '';
    emit('saved', String(r.json.id));
}
onMounted(() => form.value?.querySelector<HTMLElement>('select, input')?.focus());
</script>

<template>
    <form
        ref="form"
        class="sms-card sms-page"
        novalidate
        data-testid="gateway-form"
        @submit.prevent="save"
    >
        <h2>{{ gateway ? tr(s('edit_title'), { name: gateway.name }) : s('add_title') }}</h2>
        <p v-if="!gateway" class="sms-muted">{{ s('add_note') }}</p>

        <div class="sms-form-grid">
            <label v-if="!gateway" class="sms-field">
                <span>{{ s('kind') }}</span>
                <select v-model="kind" data-testid="gateway-kind" @change="choose">
                    <option v-for="(p, key) in presets" :key="key" :value="key">
                        {{ p.name }}
                    </option>
                    <option value="own">{{ s('kind_own') }}</option>
                    <option :value="SIDECAR">{{ s('kind_sidecar') }}</option>
                </select>
            </label>
            <label class="sms-field">
                <span>{{ s('name') }}</span>
                <input
                    v-model="name"
                    type="text"
                    maxlength="120"
                    required
                    data-testid="gateway-name"
                />
            </label>
            <label class="sms-field">
                <span>{{ s('base_url') }}</span>
                <input
                    v-model="f.base_url"
                    type="url"
                    dir="ltr"
                    spellcheck="false"
                    autocomplete="off"
                    :aria-invalid="!!wrong('base_url')"
                    data-testid="gateway-base-url"
                />
                <small :class="wrong('base_url') ? 'sms-error' : 'sms-muted'">{{
                    wrong('base_url') ??
                    s(driver === 'smpp_sidecar' ? 'base_url_sidecar' : 'base_url_hint')
                }}</small>
            </label>
            <label v-if="!gateway" class="sms-field">
                <span>{{ s('credential') }}</span>
                <input
                    v-model="credential"
                    type="password"
                    autocomplete="new-password"
                    maxlength="512"
                    data-testid="gateway-new-credential"
                />
                <small class="sms-muted">{{ s('credential_new_hint') }}</small>
            </label>
            <label class="sms-field">
                <span>{{ s('per_second') }}</span>
                <input
                    v-model="f.per_second"
                    type="number"
                    min="1"
                    max="10000"
                    :aria-invalid="!!wrong('limits.throughput_per_second')"
                    data-testid="gateway-per-second"
                />
                <small :class="wrong('limits.throughput_per_second') ? 'sms-error' : 'sms-muted'">{{
                    wrong('limits.throughput_per_second') ?? s('per_second_hint')
                }}</small>
            </label>
            <label class="sms-field">
                <span>{{ s('max_chars') }}</span>
                <input
                    v-model="f.max_chars"
                    type="number"
                    min="1"
                    :aria-invalid="!!wrong('limits.max_chars')"
                />
                <small :class="wrong('limits.max_chars') ? 'sms-error' : 'sms-muted'">{{
                    wrong('limits.max_chars') ?? s('max_chars_hint')
                }}</small>
            </label>
        </div>

        <fieldset class="sms-fieldset" data-testid="gateway-senders">
            <legend>{{ s('sender_rules') }}</legend>
            <label class="sms-field sms-short">
                <span>{{ s('sender_default') }}</span>
                <input
                    v-model="f.sender_default"
                    type="text"
                    maxlength="20"
                    :aria-invalid="!!wrong('sender.default')"
                    data-testid="gateway-sender-default"
                />
            </label>
            <div v-for="(row, i) in f.senders" :key="i" class="sms-row" data-sender-row>
                <input
                    v-model="row.prefix"
                    class="sms-in sms-prefix"
                    type="text"
                    inputmode="tel"
                    dir="ltr"
                    :aria-label="tr(s('row_prefix'), { n: i + 1 })"
                />
                <input
                    v-model="row.name"
                    class="sms-in"
                    type="text"
                    maxlength="20"
                    :aria-label="tr(s('row_sender'), { n: i + 1 })"
                />
                <button type="button" class="sms-btn" @click="f.senders.splice(i, 1)">
                    {{ s('row_remove') }}
                </button>
            </div>
            <button
                type="button"
                class="sms-btn"
                data-testid="gateway-sender-add"
                @click="f.senders.push({ prefix: '', name: '' })"
            >
                {{ s('sender_add') }}
            </button>
            <p
                v-if="wrong('sender.per_country') || wrong('sender.default')"
                class="sms-error"
                role="alert"
                tabindex="-1"
            >
                {{ wrong('sender.per_country') ?? wrong('sender.default') }}
            </p>
            <p v-else class="sms-muted">{{ s('sender_note') }}</p>
        </fieldset>

        <fieldset class="sms-fieldset" data-testid="gateway-rates">
            <legend>{{ s('rate_cards') }}</legend>
            <p v-if="gateway && !prices" class="sms-muted" data-testid="gateway-rates-hidden">
                {{ s('rates_hidden') }}
            </p>
            <template v-else>
                <div v-for="(row, i) in f.rates" :key="i" class="sms-row" data-rate-row>
                    <input
                        v-model="row.country_prefix"
                        class="sms-in sms-prefix"
                        type="text"
                        inputmode="tel"
                        dir="ltr"
                        :aria-label="tr(s('row_prefix'), { n: i + 1 })"
                    />
                    <input
                        v-model="row.price_per_segment"
                        class="sms-in sms-prefix"
                        type="text"
                        inputmode="decimal"
                        :aria-label="tr(s('row_price'), { n: i + 1 })"
                    />
                    <input
                        v-model="row.currency"
                        class="sms-in sms-currency"
                        type="text"
                        maxlength="3"
                        :aria-label="tr(s('row_currency'), { n: i + 1 })"
                    />
                    <button type="button" class="sms-btn" @click="f.rates.splice(i, 1)">
                        {{ s('row_remove') }}
                    </button>
                </div>
                <button
                    type="button"
                    class="sms-btn"
                    data-testid="gateway-rate-add"
                    @click="
                        f.rates.push({
                            country_prefix: '',
                            price_per_segment: '',
                            currency: f.rates.at(-1)?.currency ?? 'ETB',
                        })
                    "
                >
                    {{ s('rate_add') }}
                </button>
                <p v-if="wrong('rate_card')" class="sms-error" role="alert" tabindex="-1">
                    {{ wrong('rate_card') }}
                </p>
                <p v-else class="sms-muted">{{ s('rate_note') }}</p>
            </template>
        </fieldset>

        <details
            v-if="driver === 'http_generic'"
            :open="technical"
            class="sms-fieldset"
            data-testid="gateway-technical"
            @toggle="technical = ($event.target as HTMLDetailsElement).open"
        >
            <summary>{{ s('technical') }}</summary>
            <p class="sms-muted">{{ s('technical_note') }}</p>

            <h3>{{ s('tech_send') }}</h3>
            <div class="sms-form-grid">
                <label class="sms-field">
                    <span>{{ s('tech_path') }}</span>
                    <input v-model="f.path" type="text" dir="ltr" spellcheck="false" />
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_content') }}</span>
                    <select v-model="f.content_type">
                        <option value="form">{{ s('tech_content_form') }}</option>
                        <option value="multipart">{{ s('tech_content_multipart') }}</option>
                        <option value="json">{{ s('tech_content_json') }}</option>
                    </select>
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_to') }}</span>
                    <input
                        v-model="f.to"
                        type="text"
                        dir="ltr"
                        spellcheck="false"
                        :aria-invalid="!!wrong('send.fields.to')"
                        data-testid="gateway-field-to"
                    />
                    <small v-if="wrong('send.fields.to')" class="sms-error">{{
                        wrong('send.fields.to')
                    }}</small>
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_to_format') }}</span>
                    <select v-model="f.to_format">
                        <option value="e164">+251911234567</option>
                        <option value="digits">251911234567</option>
                    </select>
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_text') }}</span>
                    <input
                        v-model="f.text"
                        type="text"
                        dir="ltr"
                        spellcheck="false"
                        :aria-invalid="!!wrong('send.fields.text')"
                        data-testid="gateway-field-text"
                    />
                    <small v-if="wrong('send.fields.text')" class="sms-error">{{
                        wrong('send.fields.text')
                    }}</small>
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_sender') }}</span>
                    <input v-model="f.sender" type="text" dir="ltr" spellcheck="false" />
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_callback') }}</span>
                    <input v-model="f.callback" type="text" dir="ltr" spellcheck="false" />
                    <small class="sms-muted">{{ s('tech_callback_hint') }}</small>
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_auth') }}</span>
                    <select v-model="f.auth_style" data-testid="gateway-auth-style">
                        <option value="form_field">{{ s('tech_auth_field') }}</option>
                        <option value="bearer">{{ s('tech_auth_bearer') }}</option>
                        <option value="header">{{ s('tech_auth_header') }}</option>
                        <option value="none">{{ s('tech_auth_none') }}</option>
                    </select>
                </label>
                <label
                    v-if="f.auth_style === 'form_field' || f.auth_style === 'header'"
                    class="sms-field"
                >
                    <span>{{ s('tech_auth_name') }}</span>
                    <input
                        v-model="f.auth_name"
                        type="text"
                        dir="ltr"
                        spellcheck="false"
                        autocomplete="off"
                        :aria-invalid="!!(wrong('send.auth.field') ?? wrong('send.auth.header'))"
                        data-testid="gateway-auth-name"
                    />
                    <small
                        :class="
                            (wrong('send.auth.field') ?? wrong('send.auth.header'))
                                ? 'sms-error'
                                : 'sms-muted'
                        "
                        >{{
                            wrong('send.auth.field') ??
                            wrong('send.auth.header') ??
                            s('tech_auth_name_hint')
                        }}</small
                    >
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_id') }}</span>
                    <input v-model="f.id_path" type="text" dir="ltr" spellcheck="false" />
                    <small class="sms-muted">{{ s('tech_path_hint') }}</small>
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_error') }}</span>
                    <input
                        v-model="f.error_path"
                        type="text"
                        dir="ltr"
                        spellcheck="false"
                        data-testid="gateway-error-path"
                    />
                    <small class="sms-muted">{{ s('tech_error_hint') }}</small>
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_marker') }}</span>
                    <input v-model="f.refuse_marker" type="text" dir="ltr" spellcheck="false" />
                    <small class="sms-muted">{{ s('tech_marker_hint') }}</small>
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_probe') }}</span>
                    <input v-model="f.probe_path" type="text" dir="ltr" spellcheck="false" />
                    <small class="sms-muted">{{ s('tech_probe_hint') }}</small>
                </label>
            </div>

            <h3>{{ s('dlr_title') }}</h3>
            <div class="sms-form-grid">
                <label class="sms-field">
                    <span>{{ s('tech_status') }}</span>
                    <input v-model="f.status_path" type="text" dir="ltr" spellcheck="false" />
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_report_id') }}</span>
                    <input v-model="f.report_id_path" type="text" dir="ltr" spellcheck="false" />
                </label>
                <label class="sms-field">
                    <span>{{ s('tech_code') }}</span>
                    <input v-model="f.code_path" type="text" dir="ltr" spellcheck="false" />
                </label>
            </div>
            <p class="sms-muted">{{ s('words_note') }}</p>
            <div v-for="(row, i) in f.words" :key="i" class="sms-row" data-word-row>
                <input
                    v-model="row.word"
                    class="sms-in"
                    type="text"
                    dir="ltr"
                    spellcheck="false"
                    :aria-label="tr(s('row_word'), { n: i + 1 })"
                />
                <select
                    v-model="row.means"
                    class="sms-in"
                    :aria-label="tr(s('row_means'), { n: i + 1 })"
                >
                    <option v-for="w in dlrWords" :key="w" :value="w">{{ s('word_' + w) }}</option>
                </select>
                <button type="button" class="sms-btn" @click="f.words.splice(i, 1)">
                    {{ s('row_remove') }}
                </button>
            </div>
            <button
                type="button"
                class="sms-btn"
                @click="f.words.push({ word: '', means: dlrWords[0] ?? '' })"
            >
                {{ s('word_add') }}
            </button>
            <p v-if="wrong('dlr.mapping')" class="sms-error" role="alert" tabindex="-1">
                {{ wrong('dlr.mapping') }}
            </p>
            <label v-if="!gateway" class="sms-row">
                <input v-model="signs" type="checkbox" data-testid="gateway-signs" />
                {{ s('signs') }}
            </label>
        </details>
        <label class="sms-row">
            <input v-model="f.inbound_stop" type="checkbox" data-testid="gateway-inbound" />
            {{ s('inbound_stop') }}
        </label>
        <div v-if="f.inbound_stop && driver === 'http_generic'" class="sms-form-grid">
            <label class="sms-field">
                <span>{{ s('tech_mo_from') }}</span>
                <input v-model="f.mo_from" type="text" dir="ltr" spellcheck="false" />
                <small class="sms-muted">{{ s('tech_mo_from_hint') }}</small>
            </label>
            <label class="sms-field">
                <span>{{ s('tech_mo_text') }}</span>
                <input v-model="f.mo_text" type="text" dir="ltr" spellcheck="false" />
                <small class="sms-muted">{{ s('tech_mo_text_hint') }}</small>
            </label>
        </div>

        <p
            v-if="general"
            class="sms-error"
            role="alert"
            tabindex="-1"
            data-testid="gateway-form-refusal"
        >
            {{ general }}
        </p>
        <div class="sms-row">
            <button
                type="submit"
                class="sms-btn sms-btn-primary"
                :disabled="busy || name.trim() === ''"
                data-testid="gateway-save"
            >
                {{ gateway ? s('save') : s('add_verb') }}
            </button>
            <button type="button" class="sms-btn" @click="emit('cancel')">{{ s('cancel') }}</button>
        </div>
    </form>
</template>
