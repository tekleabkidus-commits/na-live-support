// The Telegram screens' one way to call the admin doors (routes/api.php), and the test tools and
// settings next to them: a path that starts with "/" is taken as it is.
import { ref } from 'vue';

interface Answer {
    detail?: string;
    errors?: Record<string, string[]>;
    webhook_verified?: boolean;
    redirect_missing?: boolean;
    bot?: { username: string };
    version?: number;
    changed?: number;
    updates?: { received_at: string; update: Record<string, unknown> }[];
}

function xsrf(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}

export function useTelegramAdmin(failed: () => string) {
    const busy = ref('');
    const notice = ref('');
    const problem = ref('');
    const errors = ref<Record<string, string>>({});

    /** `what` names the running action so only its own button says "working". */
    async function send(
        what: string,
        method: 'GET' | 'POST' | 'PUT' | 'DELETE',
        path: string,
        body: Record<string, unknown> = {},
    ): Promise<Answer | null> {
        if (busy.value) return null;
        busy.value = what;
        notice.value = '';
        problem.value = '';
        errors.value = {};
        try {
            const url = path.startsWith('/') ? path : `/api/staff/admin/telegram/${path}`;
            const response = await fetch(url, {
                method,
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrf(),
                },
                ...(method === 'GET' ? {} : { body: JSON.stringify(body) }),
            });
            const answer = (await response.json().catch(() => ({}))) as Answer;
            if (response.ok) return answer;
            errors.value = Object.fromEntries(
                Object.entries(answer.errors ?? {}).map(([field, list]) => [field, list[0] ?? '']),
            );
            // 404 is a row that changed under an old page; its text is not written for people.
            problem.value =
                response.status === 404
                    ? failed()
                    : (Object.values(errors.value)[0] ?? answer.detail ?? failed());
        } catch {
            problem.value = failed();
        } finally {
            busy.value = '';
        }
        return null;
    }

    return { busy, notice, problem, errors, send };
}
