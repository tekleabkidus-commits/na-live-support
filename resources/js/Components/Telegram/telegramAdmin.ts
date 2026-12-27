// The bot and connection screens' one way to call the admin doors (routes/api.php).
import { ref } from 'vue';

interface Answer {
    detail?: string;
    errors?: Record<string, string[]>;
    webhook_verified?: boolean;
    bot?: { username: string };
}

export function useTelegramAdmin(failed: () => string) {
    const busy = ref('');
    const notice = ref('');
    const problem = ref('');
    const errors = ref<Record<string, string>>({});

    /** `what` names the running action so only its own button says "working". */
    async function send(
        what: string,
        method: 'POST' | 'DELETE',
        path: string,
        body: Record<string, unknown> = {},
    ): Promise<Answer | null> {
        if (busy.value) return null;
        busy.value = what;
        notice.value = '';
        problem.value = '';
        errors.value = {};
        try {
            const response = await fetch(`/api/staff/admin/telegram/${path}`, {
                method,
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(body),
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
