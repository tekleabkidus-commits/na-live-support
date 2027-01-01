/*
 * Doc 13 FR-16 — THE RECORDER: record, stop, listen, send or discard. A lazy chunk (NFR-01).
 *
 * The recording stays on the visitor's device until Send (B3-S06); then it takes the way of every other file
 * (`POST media`, the scan, the `media` state push). The microphone is open only while the recorder shows
 * "Recording". Whatever takes the recorder away (the panel closes, another tab, Esc) closes the microphone
 * and drops the recording. Every refusal is a plain line here; the text composer below keeps working.
 */
import type { FunctionComponent } from 'preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import type { WidgetApi } from '../api';
import { t } from '../i18n';
import { open } from '../state';
import type { SentMedia } from '../types';
import { formatBytes } from './Attachments';
import { clock, Player } from './Player';

/** What browsers can write, and our server and every staff browser can read. */
const TYPES = ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus', 'audio/mp4'];
const SPEECH_BITS_PER_SECOND = 32000;
/** The browser hands over one piece a second; stopping this far before the cap keeps the last piece under it. */
const LAST_PIECE_BYTES = 64 * 1024;

type Stage = 'asking' | 'recording' | 'ready' | 'sending' | 'refused';
interface Take {
    file: File;
    url: string;
    seconds: number;
}

/** Why no recording can start here, or null. Asked before the browser shows its own question. */
function obstacle(): string | null {
    if (!window.isSecureContext) return 'voice.insecure';
    // Where the browser says so, a page that closed the microphone to its frames is not taken for a visitor who said no.
    const policy = (
        document as Document & { featurePolicy?: { allowsFeature(name: string): boolean } }
    ).featurePolicy;
    if (policy && !policy.allowsFeature('microphone')) return 'voice.page';
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined')
        return 'voice.unsupported';
    return null;
}

function refusal(e: unknown): string {
    const name = e instanceof DOMException ? e.name : '';
    if (name === 'NotAllowedError' || name === 'SecurityError') return 'voice.not_allowed';
    if (name === 'NotFoundError' || name === 'OverconstrainedError') return 'voice.no_microphone';
    if (name === 'NotSupportedError') return 'voice.unsupported';
    return 'voice.busy';
}

const VoiceRecorder: FunctionComponent<{
    api: WidgetApi;
    maxMb: number;
    onSend: (media: SentMedia) => void;
    onClose: () => void;
}> = ({ api, maxMb, onSend, onClose }) => {
    const root = useRef<HTMLElement>(null);
    const [stage, setStage] = useState<Stage>('asking');
    const [line, setLine] = useState('');
    const [seconds, setSeconds] = useState(0);
    const [take, setTake] = useState<Take | null>(null);
    const [sent, setSent] = useState({ done: 0, total: 0 });
    /** Ends what runs now and forgets it: the microphone, the clock, the upload. Nothing of it may speak afterwards. */
    const drop = useRef<() => void>(() => undefined);
    /** Ends what runs now and keeps the recording: the recording itself, or the upload. */
    const stop = useRef<() => void>(() => undefined);

    const refuse = (key: string): void => {
        setLine(t(key));
        setStage('refused');
    };

    const record = async (): Promise<void> => {
        let over = false;
        drop.current = () => (over = true);
        setLine('');
        setSeconds(0);
        setStage('asking');
        const key = obstacle();
        if (key) return refuse(key);

        let stream: MediaStream;
        try {
            stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        } catch (e) {
            if (!over) refuse(refusal(e));
            return;
        }
        const release = (): void => stream.getTracks().forEach((track) => track.stop());
        if (over) return release(); // the visitor left while the browser was still asking

        const type = TYPES.find((one) => MediaRecorder.isTypeSupported(one));
        let recorder: MediaRecorder;
        try {
            if (!type) throw new TypeError();
            recorder = new MediaRecorder(stream, {
                mimeType: type,
                audioBitsPerSecond: SPEECH_BITS_PER_SECOND,
            });
        } catch {
            release();
            return refuse('voice.unsupported');
        }

        const pieces: Blob[] = [];
        let bytes = 0;
        let began = 0;
        let ticking = 0;
        const elapsed = (): number => Math.floor((performance.now() - began) / 1000);
        const close = (): void => {
            window.clearInterval(ticking);
            release();
        };
        recorder.onstart = () => {
            began = performance.now();
            ticking = window.setInterval(() => setSeconds(elapsed()), 250);
            setStage('recording');
        };
        recorder.ondataavailable = (e) => {
            pieces.push(e.data);
            bytes += e.data.size;
            if (recorder.state === 'recording' && bytes > maxMb * 1024 * 1024 - LAST_PIECE_BYTES) {
                setLine(t('voice.full', { max_mb: maxMb }));
                recorder.stop();
            }
        };
        // Also reached when the microphone is unplugged or taken back: what was said until then is kept.
        recorder.onstop = () => {
            const length = Math.max(1, elapsed());
            close();
            if (bytes === 0) return refuse('voice.busy');
            const container = (recorder.mimeType || type || '').split(';')[0] ?? '';
            const file = new File(pieces, 'voice-note.' + container.slice(6), { type: container });
            const url = URL.createObjectURL(file);
            drop.current = () => URL.revokeObjectURL(url);
            setSeconds(length);
            setTake({ file, url, seconds: length });
            setStage('ready');
        };
        stop.current = () => {
            if (recorder.state !== 'inactive') recorder.stop();
        };
        drop.current = () => {
            recorder.onstart = recorder.ondataavailable = recorder.onstop = null;
            stop.current();
            close();
        };
        try {
            recorder.start(1000);
        } catch {
            drop.current();
            refuse('voice.busy');
        }
    };

    const send = async (): Promise<void> => {
        if (!take) return;
        let over = false;
        const controller = new AbortController();
        const keep = drop.current;
        stop.current = () => controller.abort();
        drop.current = () => {
            over = true;
            controller.abort();
            keep();
        };
        setLine('');
        setSent({ done: 0, total: take.file.size });
        setStage('sending');
        const r = await api.upload(
            take.file,
            (done, total) => {
                if (!over) setSent({ done, total });
            },
            controller.signal,
        );
        if (over) return;
        if (r.ok && typeof r.body.upload_id === 'string') {
            onSend({
                reference: r.body.upload_id,
                mime: take.file.type,
                duration_seconds: take.seconds,
            });
            onClose();
            return;
        }
        // Not sent: the recording is still here, and Send is still here.
        drop.current = keep;
        if (r.status === 413) setLine(t('upload.too_large', { max_mb: maxMb }));
        else if (r.status !== -1) setLine(t('voice.not_sent')); // -1: the visitor cancelled
        setStage('ready');
    };

    useEffect(() => {
        if (open.value) void record(); // closed again while this chunk was loading: ask for no microphone
        return () => drop.current();
    }, []);

    // The panel stays loaded when it is closed, so its closing has to be heard here.
    const shown = open.value;
    useEffect(() => {
        if (!shown) onClose();
    }, [shown]);

    // The next step gets the focus, except when the visitor is writing in the composer meanwhile.
    useEffect(() => {
        const now = document.activeElement;
        if (
            !now ||
            now === document.body ||
            now.getAttribute('role') === 'dialog' ||
            root.current?.contains(now)
        )
            (
                root.current?.querySelector<HTMLElement>('[data-next]') ??
                root.current?.querySelector('button')
            )?.focus();
    }, [stage]);

    const spoken =
        stage === 'recording'
            ? t('voice.recording')
            : stage === 'ready' && take
              ? t('voice.ready', { count: take.seconds })
              : '';

    return (
        <section
            ref={root}
            class="nlw-voice"
            data-role="voice"
            data-stage={stage}
            aria-label={t('upload.voice')}
            onKeyDown={(e) => {
                if (e.key !== 'Escape') return;
                e.stopPropagation(); // Esc closes the innermost thing first, as with the lightbox
                onClose();
            }}
        >
            <span class="nlw-sr" role="status">
                {spoken}
            </span>
            {stage === 'asking' ? <span>{t('voice.asking')}</span> : null}
            {stage === 'recording' ? (
                <span class="nlw-voice-live">
                    <i class="nlw-voice-dot" aria-hidden="true" />
                    <strong>{t('voice.recording')}</strong>
                    <span role="timer" data-role="voice-time">
                        {clock(seconds)}
                    </span>
                </span>
            ) : null}
            {take && (stage === 'ready' || stage === 'sending') ? (
                <span class="nlw-voice-live">
                    <Player url={take.url} seconds={take.seconds} />
                    <span data-role="voice-time">{clock(take.seconds)}</span>
                </span>
            ) : null}
            {stage === 'sending' ? (
                <small>
                    {t('upload.uploading', {
                        done: formatBytes(sent.done),
                        total: formatBytes(sent.total),
                    })}
                    <progress max={sent.total || 1} value={sent.done} />
                </small>
            ) : null}
            {line ? (
                <p class="nlw-voice-line" role="alert">
                    {line}
                </p>
            ) : null}
            <span class="nlw-voice-actions">
                <button
                    type="button"
                    class="nlw-btn"
                    data-role="voice-discard"
                    onClick={() => (stage === 'sending' ? stop.current() : onClose())}
                >
                    {stage === 'refused'
                        ? t('header.close')
                        : stage === 'asking' || stage === 'sending'
                          ? t('upload.cancel')
                          : t('voice.discard')}
                </button>
                {stage === 'recording' ? (
                    <button
                        type="button"
                        class="nlw-btn nlw-primary"
                        data-next
                        data-role="voice-stop"
                        onClick={() => stop.current()}
                    >
                        {t('voice.stop')}
                    </button>
                ) : null}
                {stage === 'ready' ? (
                    <button
                        type="button"
                        class="nlw-btn nlw-primary"
                        data-next
                        data-role="voice-send"
                        onClick={() => void send()}
                    >
                        {t('voice.send')}
                    </button>
                ) : null}
                {stage === 'refused' ? (
                    <button
                        type="button"
                        class="nlw-btn"
                        data-next
                        data-role="voice-again"
                        onClick={() => void record()}
                    >
                        {t('retry.action')}
                    </button>
                ) : null}
            </span>
        </section>
    );
};

export default VoiceRecorder;
