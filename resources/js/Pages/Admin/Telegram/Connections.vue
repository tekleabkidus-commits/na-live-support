<script setup lang="ts">
// B6-S02 — Business connection lifecycle (FR-07…10). Frames C01–C15: connect
// checklist (C01), confirm gate (C02) and its failures (C03/C04/C05/C09),
// registry (C08/C15), loss states (C10–C14). Tokens only; both colourways;
// both viewports; strings server-localized. 375 checklist is phone-operable
// (≥44px controls) — the connect flow happens next to the support phone.
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import ConnectionStatePill from '../../../Components/Telegram/ConnectionStatePill.vue';
import StepChecklist from '../../../Components/Telegram/StepChecklist.vue';
import TelegramScreen from '../../../Components/Telegram/TelegramScreen.vue';
import { useTelegramAdmin } from '../../../Components/Telegram/telegramAdmin';

type Connection = {
    id: string;
    connection_id: string; // Telegram's own id — the confirm and reject doors are keyed by it
    bot_username: string;
    account_name: string;
    account_username: string | null;
    state: 'pending' | 'active' | 'paused' | 'revoked';
    can_reply: boolean;
    can_reject?: boolean; // read-only and never confirmed (EC-01)
    last_inbound: string | null;
    sends_blocked: number;
};

const props = defineProps<{
    connections: Connection[];
    pending: Connection | null; // C02 confirm gate
    t: Record<string, string>;
    nav: Record<string, string>;
    can: Record<string, boolean>;
    checklist: Array<{ label: string; status: 'done' | 'active' | 'pending'; hint?: string }>;
}>();

const confirmName = ref('');
const checking = ref(false);
const { busy, notice, problem, send } = useTelegramAdmin(() => text('failed'));
const nameMatches = computed(
    () => props.pending !== null && confirmName.value.trim() === props.pending.account_name.trim(),
);
const facts = computed(() => {
    const account = props.pending;
    if (!account) return [];
    return [
        [
            text('label_username'),
            account.account_username ? '@' + account.account_username : text('no_username'),
        ],
        [text('label_bot'), '@' + account.bot_username],
        [text('label_can_reply'), text(account.can_reply ? 'yes' : 'no')],
        [text('label_connection'), account.connection_id],
    ];
});
const tabs = computed(() => [
    ...(props.can['telegram.bots.view']
        ? [
              {
                  key: 'bots',
                  href: '/admin/telegram/bots',
                  label: text('open_bots'),
                  active: false,
              },
          ]
        : []),
    {
        key: 'connections',
        href: '/admin/telegram/connections',
        label: text('tab'),
        active: true,
    },
]);

function text(key: string, name = ''): string {
    return (props.t[key] ?? '').replaceAll(':name', name);
}

async function decide(
    action: 'confirm' | 'reject',
    account: Connection | null = props.pending,
): Promise<void> {
    if (!account || (action === 'confirm' && !nameMatches.value)) return;
    const answer = await send(
        action,
        'POST',
        `connections/${encodeURIComponent(account.connection_id)}/${action}`,
    );
    confirmName.value = '';
    if (answer)
        notice.value = text(action === 'confirm' ? 'confirmed' : 'rejected', account.account_name);
    // Reload on a refusal too: it means this page was showing something already decided.
    router.reload();
}

/** FR-07: Telegram tells us about the account; the admin asks whether it has arrived. */
function check(): void {
    notice.value = '';
    problem.value = '';
    router.reload({
        onStart: () => (checking.value = true),
        onFinish: () => (checking.value = false),
        onSuccess: () => {
            if (props.pending === null) notice.value = text('none_waiting');
        },
    });
}
</script>

<template>
    <TelegramScreen
        :nav="nav"
        :title="text('title')"
        :subtitle="text('intro')"
        :tabs="tabs"
        :notice="notice"
        :problem="problem"
    >
        <div class="max-w-[1100px]">
            <!-- C01 — connect checklist (phone-operable at 375) -->
            <section data-frame="C01" class="mt-6">
                <h2 class="text-sm font-semibold" :style="{ color: 'var(--ds-text-primary)' }">
                    {{ t.checklist_title }}
                </h2>
                <div class="mt-3">
                    <StepChecklist
                        :steps="checklist"
                        :status-words="{
                            done: t.step_done ?? '',
                            active: t.step_active ?? '',
                            pending: t.step_pending ?? '',
                        }"
                    />
                </div>
                <button
                    v-if="!pending"
                    type="button"
                    data-action="refresh"
                    :disabled="checking"
                    class="mt-3 min-h-[44px] rounded-lg border px-4 text-sm font-medium disabled:opacity-60"
                    :style="{
                        borderColor: 'var(--ds-border-strong)',
                        background: 'var(--ds-panel-bg)',
                    }"
                    @click="check"
                >
                    {{ t.refresh }}
                </button>
            </section>

            <!-- C02 — the confirm gate (SEC-04): typed-name confirmation -->
            <section
                v-if="pending"
                data-frame="C02"
                class="mt-8 rounded-xl border p-5"
                :style="{ borderColor: 'var(--ds-warn-border)', background: 'var(--ds-warn-bg)' }"
            >
                <div class="flex items-center gap-2">
                    <ConnectionStatePill state="pending" :label="t.state_pending ?? ''" />
                    <h2 class="text-sm font-semibold" :style="{ color: 'var(--ds-warn-text)' }">
                        {{ t.confirm_title }}
                    </h2>
                </div>
                <p class="mt-2 text-sm" :style="{ color: 'var(--ds-text-primary)' }">
                    {{ t.confirm_account }} <strong>{{ pending.account_name }}</strong>
                </p>
                <p class="mt-1 text-sm" :style="{ color: 'var(--ds-text-primary)' }">
                    {{ t.confirm_help }}
                </p>
                <dl
                    class="mt-3 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm"
                    :style="{ color: 'var(--ds-text-primary)' }"
                >
                    <template v-for="[label, value] in facts" :key="label">
                        <dt class="font-medium">{{ label }}</dt>
                        <dd class="break-all">{{ value }}</dd>
                    </template>
                </dl>
                <label
                    class="mt-3 block text-xs font-medium"
                    :style="{ color: 'var(--ds-text-label)' }"
                    for="confirm-name"
                    >{{ t.confirm_type_label }}</label
                >
                <input
                    id="confirm-name"
                    v-model="confirmName"
                    autocomplete="off"
                    class="mt-1 min-h-[44px] w-full rounded-lg border px-3 py-2 text-sm"
                    :style="{
                        borderColor: 'var(--ds-border-strong)',
                        background: 'var(--ds-panel-bg)',
                        color: 'var(--ds-text-primary)',
                    }"
                />
                <div class="mt-3 flex gap-2">
                    <button
                        type="button"
                        data-action="confirm"
                        class="min-h-[44px] rounded-lg px-4 text-sm font-semibold"
                        :disabled="!nameMatches || busy !== ''"
                        :style="
                            nameMatches && busy === ''
                                ? {
                                      background: 'var(--ds-accent)',
                                      color: 'var(--ds-accent-contrast)',
                                  }
                                : {
                                      background: 'var(--ds-inset-bg)',
                                      color: 'var(--ds-text-muted)',
                                  }
                        "
                        @click="decide('confirm')"
                    >
                        {{ t.confirm_yes }}
                    </button>
                    <button
                        type="button"
                        data-action="reject"
                        :disabled="busy !== ''"
                        class="min-h-[44px] rounded-lg border px-4 text-sm font-medium disabled:opacity-60"
                        :style="{
                            borderColor: 'var(--ds-danger-border)',
                            color: 'var(--ds-danger-text)',
                        }"
                        @click="decide('reject')"
                    >
                        {{ t.confirm_reject }}
                    </button>
                </div>
            </section>

            <!-- C08/C15 — connections registry -->
            <section
                data-frame="C08"
                class="mt-8 overflow-hidden rounded-xl border"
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
                                {{ t.col_account }}
                            </th>
                            <th class="px-4 py-2 text-[11px] font-semibold uppercase tracking-wide">
                                {{ t.col_state }}
                            </th>
                            <th
                                class="hidden px-4 py-2 text-[11px] font-semibold uppercase tracking-wide sm:table-cell"
                            >
                                {{ t.col_last_inbound }}
                            </th>
                            <th
                                class="hidden px-4 py-2 text-[11px] font-semibold uppercase tracking-wide sm:table-cell"
                            >
                                {{ t.col_sends_blocked }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="connections.length === 0">
                            <td
                                colspan="4"
                                class="px-4 py-4"
                                :style="{ color: 'var(--ds-text-muted)' }"
                            >
                                {{ t.empty }}
                            </td>
                        </tr>
                        <tr
                            v-for="c in connections"
                            :key="c.id"
                            class="border-t"
                            :style="{ borderColor: 'var(--ds-border-soft)' }"
                            :data-connection="c.id"
                        >
                            <td class="px-4 py-3">
                                <p class="font-medium" :style="{ color: 'var(--ds-text-primary)' }">
                                    {{ c.account_name }}
                                </p>
                                <p
                                    v-if="c.account_username"
                                    class="text-xs"
                                    :style="{ color: 'var(--ds-text-muted)' }"
                                >
                                    @{{ c.account_username }}
                                </p>
                            </td>
                            <td class="px-4 py-3">
                                <ConnectionStatePill
                                    :state="c.state"
                                    :label="t['state_' + c.state] ?? ''"
                                />
                                <button
                                    v-if="c.can_reject"
                                    type="button"
                                    data-action="reject-paused"
                                    :aria-label="`${t.confirm_reject}: ${c.account_name}`"
                                    :disabled="busy !== ''"
                                    class="ms-2 min-h-[44px] rounded-lg border px-3 text-xs font-medium disabled:opacity-60"
                                    :style="{
                                        borderColor: 'var(--ds-danger-border)',
                                        color: 'var(--ds-danger-text)',
                                    }"
                                    @click="decide('reject', c)"
                                >
                                    {{ t.confirm_reject }}
                                </button>
                            </td>
                            <td
                                class="hidden px-4 py-3 text-xs sm:table-cell"
                                :style="{ color: 'var(--ds-text-secondary)' }"
                            >
                                {{ c.last_inbound ?? '—' }}
                            </td>
                            <td
                                class="hidden px-4 py-3 text-xs sm:table-cell"
                                :style="{ color: 'var(--ds-text-secondary)' }"
                            >
                                {{ c.sends_blocked }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>
    </TelegramScreen>
</template>
