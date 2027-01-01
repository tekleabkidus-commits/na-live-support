import type { FunctionComponent } from 'preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { t } from '../i18n';

/** Doc 13 SEC-06, Doc 16 T-02: the visitor's own chat to an address they type. The address is used once and kept nowhere. */
export const TranscriptMail: FunctionComponent<{
    onSend: (email: string) => Promise<number>;
    onClose: () => void;
}> = (p) => {
    const [email, setEmail] = useState('');
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState('');
    const [sent, setSent] = useState(false);
    const field = useRef<HTMLInputElement>(null);
    useEffect(() => field.current?.focus(), []);

    const send = async (e: Event): Promise<void> => {
        e.preventDefault();
        if (busy) return;
        setBusy(true);
        setProblem('');
        const status = await p.onSend(email.trim());
        setBusy(false);
        if (status === 200) setSent(true);
        else
            setProblem(
                t(
                    status === 422
                        ? 'transcript.address_wrong'
                        : status === 429
                          ? 'transcript.rate_limited'
                          : status === 503
                            ? 'transcript.held'
                            : 'retry.body',
                ),
            );
    };

    return (
        <form
            class="nlw-form nlw-mail"
            data-role="transcript-mail"
            noValidate
            onSubmit={(e) => void send(e)}
        >
            {sent ? (
                <p class="nlw-field-note" role="status">
                    ✓ {t('transcript.email_sent')}
                </p>
            ) : (
                <div class="nlw-field">
                    <label for="nlw-mail-to">{t('transcript.email_label')}</label>
                    <input
                        id="nlw-mail-to"
                        ref={field}
                        type="email"
                        autocomplete="email"
                        inputMode="email"
                        value={email}
                        aria-invalid={problem !== ''}
                        aria-describedby={problem ? 'nlw-mail-no' : undefined}
                        onInput={(e) => setEmail((e.target as HTMLInputElement).value)}
                    />
                    {problem ? (
                        <p id="nlw-mail-no" class="nlw-error" role="alert">
                            {problem}
                        </p>
                    ) : null}
                </div>
            )}
            <div class="nlw-list nlw-list-2col">
                {sent ? null : (
                    <button type="submit" class="nlw-btn nlw-primary" disabled={busy}>
                        {t('transcript.email_send')}
                    </button>
                )}
                <button type="button" class="nlw-btn" onClick={p.onClose}>
                    {t('transcript.email_cancel')}
                </button>
            </div>
        </form>
    );
};
