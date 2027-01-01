import type { FunctionComponent } from 'preact';
import { t } from '../i18n';

/** m:ss, for the eye. A screen reader gets the sentence `voice.length` instead. */
export function clock(seconds: number): string {
    return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
}

/**
 * A voice note (Doc 04 §9): the browser's own player, which a keyboard and a screen reader can work.
 * A recording that Chrome made does not carry its length. One jump to its end makes the browser find it;
 * without that the scrubber stays dead.
 */
export const Player: FunctionComponent<{ url: string; seconds: number | null }> = ({
    url,
    seconds,
}) => (
    <audio
        class="nlw-player"
        controls
        preload="metadata"
        src={url}
        aria-label={seconds === null ? t('upload.voice') : t('voice.length', { count: seconds })}
        onLoadedMetadata={(e) => {
            const audio = e.currentTarget;
            if (audio.duration !== Infinity) return;
            audio.addEventListener('timeupdate', () => (audio.currentTime = 0), { once: true });
            audio.currentTime = 1e101;
        }}
    />
);
