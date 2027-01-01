<script setup lang="ts">
// B6-S01 — Telegram bot registry & connection method (FR-01…05).
// Frames: A01–A08 (registry, empty, loading, archive with its cascade, connect form)
// + B01 (mode selector, part of the same form). Tokens only; both colourways via
// [data-theme]; both viewports via responsive classes; strings server-localized.
// The pasted bot token lives in this form until the server accepts it, then is dropped.
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import ArchiveBotDialog from '../../../Components/Telegram/ArchiveBotDialog.vue';
import ConnectionAlerts, {
    type ConnectionAlert,
} from '../../../Components/Telegram/ConnectionAlerts.vue';
import HealthRollupPill from '../../../Components/Telegram/HealthRollupPill.vue';
import MethodDialog from '../../../Components/Telegram/MethodDialog.vue';
import TelegramScreen from '../../../Components/Telegram/TelegramScreen.vue';
import { useTelegramAdmin } from '../../../Components/Telegram/telegramAdmin';

type Bot = {
    id: string;
    username: string;
    display_name: string;
    mode: 'direct' | 'business' | 'hybrid';
    status: 'active' | 'archived';
    health: 'healthy' | 'degraded' | 'down';
    connections: number;
};

const props = defineProps<{
    bots: Bot[];
    connectionAlerts?: ConnectionAlert[];
    connectionAlertsLink?: string;
    loading?: boolean;
    t: Record<string, string>; // server-localized strings (en/am)
    nav: Record<string, string>;
    tabs: { key: string; href: string; label: string; active: boolean }[];
    can: Record<string, boolean>;
    mode: 'direct' | 'business' | 'hybrid';
}>();

const token = ref('');
const selectedMode = ref(props.mode);
const connectedAccountBot = ref(false); // FR-07: a business/hybrid bot has a second step
const redirectMissing = ref(false); // BR-06: a business bot without its redirect message
const archiving = ref<Bot | null>(null);
const changing = ref<Bot | null>(null);
const { busy, notice, problem, errors, send } = useTelegramAdmin(() => text('failed'));

const isEmpty = computed(() => props.bots.length === 0);
const canManage = computed(() => props.can['telegram.bots.manage'] ?? false);
const canConnections = computed(() => props.can['telegram.connections.manage'] ?? false);
function text(key: string, username = ''): string {
    return (props.t[key] ?? '').replaceAll(':name', username);
}
function finish(message: string): void {
    notice.value = message;
    router.reload();
}

function forgetNextSteps(): void {
    connectedAccountBot.value = false;
    redirectMissing.value = false;
}

async function connect(): Promise<void> {
    forgetNextSteps();
    const answer = await send('connect', 'POST', 'bots', {
        bot_token: token.value.trim(),
        mode: selectedMode.value,
    });
    if (!answer) return;
    token.value = '';
    connectedAccountBot.value = selectedMode.value !== 'direct';
    finish(
        text(
            answer.webhook_verified ? 'connected' : 'connected_unverified',
            answer.bot?.username ?? '',
        ),
    );
}
async function reRegister(bot: Bot): Promise<void> {
    forgetNextSteps();
    const answer = await send(bot.id, 'POST', `bots/${bot.id}/re-register`);
    if (answer)
        finish(
            text(answer.webhook_verified ? 'reregistered' : 'connected_unverified', bot.username),
        );
}
function openArchive(bot: Bot): void {
    problem.value = '';
    archiving.value = bot;
}
function openMethod(bot: Bot): void {
    problem.value = '';
    changing.value = bot;
}
async function changeMethod(method: Bot['mode'], confirmed: boolean): Promise<void> {
    const bot = changing.value;
    if (!bot) return;
    forgetNextSteps();
    const answer = await send('method', 'PUT', `bots/${bot.id}/mode`, { mode: method, confirmed });
    if (answer) {
        changing.value = null;
        connectedAccountBot.value = method !== 'direct' && bot.connections === 0;
        redirectMissing.value = answer.redirect_missing ?? false;
        finish(text('method_saved', bot.username).replaceAll(':method', text('mode_' + method)));
    } else {
        router.reload(); // an account may have connected while the box was open
    }
}
async function archive(cascade: boolean): Promise<void> {
    const bot = archiving.value;
    if (!bot) return;
    forgetNextSteps();
    const answer = await send('archive', 'DELETE', `bots/${bot.id}`, {
        cascade_acknowledged: cascade,
    });
    if (answer) {
        archiving.value = null;
        finish(text('archived', bot.username));
    } else {
        router.reload(); // an account may have connected while the box was open
    }
}
</script>

<template>
    <TelegramScreen
        :nav="nav"
        :title="text('title')"
        :subtitle="text('subtitle')"
        :tabs="tabs"
        :notice="notice"
        :problem="archiving || changing || errors.bot_token || errors.mode ? '' : problem"
    >
        <template #notice-more>
            <template v-if="connectedAccountBot && canConnections">
                {{ text('next_business') }}
                <a
                    href="/admin/telegram/connections"
                    data-testid="next-connections"
                    class="font-semibold underline"
                    >{{ text('open_connections') }}</a
                >
            </template>
            <template v-if="redirectMissing">
                {{ text('redirect_missing') }}
                <a
                    href="/admin/telegram/templates"
                    data-testid="next-redirect"
                    class="font-semibold underline"
                    >{{ text('open_messages') }}</a
                >
            </template>
        </template>

        <div class="max-w-[1100px]">
            <!-- FR-09/SEC-04: support accounts that do not work -->
            <ConnectionAlerts
                class="mt-4"
                :alerts="connectionAlerts ?? []"
                :link-text="canConnections ? (connectionAlertsLink ?? '') : ''"
            />

            <!-- A07 — empty state -->
            <div
                v-if="isEmpty && !loading"
                data-frame="A07"
                class="mt-6 rounded-xl border border-dashed p-8 text-center"
                :style="{
                    borderColor: 'var(--ds-border-strong)',
                    background: 'var(--ds-panel-soft)',
                }"
            >
                <p class="text-sm font-medium" :style="{ color: 'var(--ds-text-primary)' }">
                    {{ t.empty_title }}
                </p>
                <p class="mx-auto mt-1 max-w-md text-xs" :style="{ color: 'var(--ds-text-muted)' }">
                    {{ t.empty_body }}
                </p>
            </div>

            <!-- A08 — loading -->
            <div v-else-if="loading" data-frame="A08" class="mt-6 space-y-2" aria-busy="true">
                <div
                    v-for="i in 3"
                    :key="i"
                    class="h-12 animate-pulse rounded-lg"
                    :style="{ background: 'var(--ds-panel-soft)' }"
                />
            </div>

            <!-- A01/A05 — bot registry table -->
            <div
                v-else
                data-frame="A01"
                class="mt-6 overflow-x-auto rounded-xl border"
                :style="{ borderColor: 'var(--ds-border)', background: 'var(--ds-panel-bg)' }"
            >
                <table class="w-full text-start text-sm">
                    <thead>
                        <tr
                            :style="{
                                background: 'var(--ds-panel-soft)',
                                color: 'var(--ds-text-label)',
                            }"
                        >
                            <th class="px-4 py-2 text-[11px] font-semibold uppercase tracking-wide">
                                {{ t.col_bot }}
                            </th>
                            <th class="px-4 py-2 text-[11px] font-semibold uppercase tracking-wide">
                                {{ t.col_mode }}
                            </th>
                            <th class="px-4 py-2 text-[11px] font-semibold uppercase tracking-wide">
                                {{ t.col_health }}
                            </th>
                            <th
                                class="hidden px-4 py-2 text-[11px] font-semibold uppercase tracking-wide sm:table-cell"
                            >
                                {{ t.col_connections }}
                            </th>
                            <th
                                v-if="canManage"
                                class="px-4 py-2 text-[11px] font-semibold uppercase tracking-wide"
                            >
                                {{ t.col_actions }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="bot in bots"
                            :key="bot.id"
                            class="border-t"
                            :style="{ borderColor: 'var(--ds-border-soft)' }"
                            :data-bot="bot.username"
                        >
                            <td class="px-4 py-3">
                                <p class="font-medium" :style="{ color: 'var(--ds-text-primary)' }">
                                    {{ bot.display_name }}
                                </p>
                                <p class="text-xs" :style="{ color: 'var(--ds-text-muted)' }">
                                    @{{ bot.username }}
                                </p>
                            </td>
                            <td class="px-4 py-3">
                                <span
                                    class="rounded-full px-2 py-0.5 text-[11px] font-medium"
                                    :style="{
                                        background: 'var(--ds-inset-bg)',
                                        color: 'var(--ds-text-secondary)',
                                    }"
                                    >{{ t['mode_' + bot.mode] ?? '' }}</span
                                >
                            </td>
                            <td class="px-4 py-3">
                                <HealthRollupPill
                                    :status="bot.health"
                                    :label="t['health_' + bot.health] ?? ''"
                                />
                            </td>
                            <td
                                class="hidden px-4 py-3 text-sm sm:table-cell"
                                :style="{ color: 'var(--ds-text-secondary)' }"
                            >
                                {{ bot.connections }}
                            </td>
                            <td v-if="canManage" class="px-4 py-2">
                                <div class="flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        data-action="reregister"
                                        :disabled="busy !== ''"
                                        class="min-h-[44px] rounded-lg border px-3 text-xs font-medium disabled:opacity-60"
                                        :style="{ borderColor: 'var(--ds-border-strong)' }"
                                        @click="reRegister(bot)"
                                    >
                                        {{ busy === bot.id ? t.reregistering : t.reregister }}
                                    </button>
                                    <button
                                        type="button"
                                        data-action="method"
                                        :disabled="busy !== ''"
                                        class="min-h-[44px] rounded-lg border px-3 text-xs font-medium disabled:opacity-60"
                                        :style="{ borderColor: 'var(--ds-border-strong)' }"
                                        @click="openMethod(bot)"
                                    >
                                        {{ t.method_change }}
                                    </button>
                                    <button
                                        type="button"
                                        data-action="archive"
                                        :disabled="busy !== ''"
                                        class="min-h-[44px] rounded-lg border px-3 text-xs font-medium disabled:opacity-60"
                                        :style="{
                                            borderColor: 'var(--ds-danger-border)',
                                            color: 'var(--ds-danger-text)',
                                        }"
                                        @click="openArchive(bot)"
                                    >
                                        {{ t.archive }}
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p
                v-if="!canManage"
                data-testid="bots-read-only"
                class="mt-6 text-sm"
                :style="{ color: 'var(--ds-text-secondary)' }"
            >
                {{ t.read_only }}
            </p>

            <!-- §C + §D — connect a bot: its token (A02–A04) and its connection method (B01) -->
            <form
                v-else
                data-frame="A02"
                data-testid="connect-bot"
                class="mt-8 rounded-xl border p-5"
                :style="{ borderColor: 'var(--ds-border)', background: 'var(--ds-panel-bg)' }"
                @submit.prevent="connect"
            >
                <h2 class="text-sm font-semibold" :style="{ color: 'var(--ds-text-primary)' }">
                    {{ t.wizard_title }}
                </h2>
                <label
                    class="mt-3 block text-xs font-medium"
                    :style="{ color: 'var(--ds-text-label)' }"
                    for="tg-token"
                    >{{ t.token_label }}</label
                >
                <input
                    id="tg-token"
                    v-model="token"
                    type="password"
                    autocomplete="off"
                    spellcheck="false"
                    required
                    :aria-invalid="errors.bot_token ? true : undefined"
                    :aria-describedby="errors.bot_token ? 'tg-token-error' : 'tg-token-help'"
                    class="mt-1 min-h-[44px] w-full rounded-lg border px-3 py-2 text-sm"
                    :style="{
                        borderColor: 'var(--ds-border-strong)',
                        background: 'var(--ds-panel-soft)',
                        color: 'var(--ds-text-primary)',
                    }"
                    :placeholder="t.token_placeholder"
                />
                <!-- A04 — token rejected -->
                <p
                    v-if="errors.bot_token"
                    id="tg-token-error"
                    data-frame="A04"
                    class="mt-2 text-sm"
                    role="alert"
                    :style="{ color: 'var(--ds-danger-text)' }"
                >
                    {{ errors.bot_token }}
                </p>
                <p
                    id="tg-token-help"
                    class="mt-2 text-xs"
                    :style="{ color: 'var(--ds-text-muted)' }"
                >
                    {{ t.token_help }}
                </p>

                <div data-frame="B01" class="mt-6">
                    <h2 class="text-sm font-semibold" :style="{ color: 'var(--ds-text-primary)' }">
                        {{ t.mode_title }}
                    </h2>
                    <div
                        class="mt-3 inline-flex rounded-lg border p-0.5"
                        role="radiogroup"
                        :aria-label="t.mode_title"
                        :style="{
                            borderColor: 'var(--ds-border-strong)',
                            background: 'var(--ds-panel-soft)',
                        }"
                    >
                        <button
                            v-for="m in ['direct', 'business', 'hybrid']"
                            :key="m"
                            type="button"
                            role="radio"
                            :aria-checked="selectedMode === m"
                            :data-mode-option="m"
                            class="rounded-md px-3 py-1.5 text-xs font-medium"
                            :style="
                                selectedMode === m
                                    ? {
                                          background: 'var(--ds-accent)',
                                          color: 'var(--ds-accent-contrast)',
                                      }
                                    : { color: 'var(--ds-text-secondary)' }
                            "
                            @click="selectedMode = m as typeof selectedMode"
                        >
                            {{ t['mode_' + m] ?? '' }}
                            <!-- Class-1 (technical/a11y): the green "recommended"
                             hue fails contrast on the SELECTED button's dark
                             accent (N-18 has no override), so on the selected
                             option it takes the accent-contrast colour; the
                             green shows on the unselected option as drawn. -->
                            <span
                                v-if="m === 'business'"
                                class="ms-1 text-[10px]"
                                :style="{
                                    color:
                                        selectedMode === m
                                            ? 'var(--ds-accent-contrast)'
                                            : 'var(--ds-success-text)',
                                }"
                                >{{ t.mode_recommended }}</span
                            >
                        </button>
                    </div>
                    <p class="mt-2 text-xs" :style="{ color: 'var(--ds-text-muted)' }">
                        {{ t['mode_help_' + selectedMode] }}
                    </p>
                    <p
                        v-if="errors.mode"
                        role="alert"
                        class="mt-2 text-sm"
                        :style="{ color: 'var(--ds-danger-text)' }"
                    >
                        {{ errors.mode }}
                    </p>
                </div>

                <button
                    type="submit"
                    data-action="connect"
                    :disabled="busy !== '' || token.trim() === ''"
                    class="mt-5 min-h-[44px] rounded-lg px-4 text-sm font-semibold"
                    :style="
                        busy === '' && token.trim() !== ''
                            ? {
                                  background: 'var(--ds-accent)',
                                  color: 'var(--ds-accent-contrast)',
                              }
                            : {
                                  background: 'var(--ds-inset-bg)',
                                  color: 'var(--ds-text-muted)',
                              }
                    "
                >
                    {{ busy === 'connect' ? t.connecting : t.connect }}
                </button>
            </form>
        </div>

        <ArchiveBotDialog
            v-if="archiving"
            :t="t"
            :username="archiving.username"
            :connections="archiving.connections"
            :busy="busy === 'archive'"
            :problem="problem"
            @confirm="archive"
            @cancel="archiving = null"
        />
        <MethodDialog
            v-if="changing"
            :t="t"
            :username="changing.username"
            :current="changing.mode"
            :connections="changing.connections"
            :busy="busy === 'method'"
            :problem="problem"
            @confirm="changeMethod"
            @cancel="changing = null"
        />
    </TelegramScreen>
</template>
