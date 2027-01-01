import type { ComponentChildren, FunctionComponent } from 'preact';
import { useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { save, useFile } from '../files';
import { t } from '../i18n';
import type { Message } from '../types';
import { Player } from './Player';

type Item = Message['media'][number];

export const lightbox = signal<{ url: string; alt: string } | null>(null);

/** Shows a file when it is here. One that did not come is said, and can be asked for again: never a broken icon. */
const Fetched: FunctionComponent<{
    path: string;
    children: (src: string) => ComponentChildren;
}> = ({ path, children }) => {
    const { src, again } = useFile(path);
    if (src) return <>{children(src)}</>;
    if (src === undefined) return <span class="nlw-skeleton nlw-media-wait" aria-hidden="true" />;
    return (
        <button type="button" class="nlw-media-doc" data-role="media-again" onClick={again}>
            {t('media.not_loaded')} {t('retry.action')}
        </button>
    );
};

/** A picture in an article of the Help tab. */
export const Picture: FunctionComponent<{ path: string; alt: string }> = ({ path, alt }) => (
    <Fetched path={path}>{(src) => <img src={src} alt={alt} />}</Fetched>
);

/** A file that the visitor sent came without its name. */
const nameOf = (item: Item): string => {
    const type = /^\w+\/(\w{2,4})$/.exec(item.mime ?? '')?.[1];
    return item.name ?? (type ? 'file.' + type : 'file');
};

const Saved: FunctionComponent<{ path: string; item: Item }> = ({ path, item }) => {
    const [state, setState] = useState<'' | 'busy' | 'failed'>('');
    return (
        <button
            type="button"
            class="nlw-media-doc"
            data-role="media"
            aria-busy={state === 'busy'}
            onClick={() => {
                if (state === 'busy') return;
                setState('busy');
                void save(path, nameOf(item)).then((done) => setState(done ? '' : 'failed'));
            }}
        >
            <span aria-hidden="true">▤</span> {item.name ?? item.mime ?? item.kind ?? ''}{' '}
            {item.bytes ? '· ' + Math.round(item.bytes / 1024) + ' KB' : ''}
            <span role="status">
                {state === 'failed' ? t('media.not_loaded') + ' ' + t('retry.action') : ''}
            </span>
        </button>
    );
};

/** D15/G06: a clean image is a thumbnail that opens the themed lightbox; a document is a card; pending/blocked are labeled, never a broken icon. */
export const MediaItem: FunctionComponent<{ item: Item }> = ({ item }) => {
    if (item.scan !== 'clean' || !item.url) {
        return (
            <span
                class="nlw-media-state"
                data-role="media-state"
                data-scan={item.scan ?? 'pending'}
            >
                {item.scan === 'pending' || item.scan === 'scanning'
                    ? t('media.checking')
                    : t('media.blocked')}
            </span>
        );
    }
    if (item.kind === 'photo') {
        const alt = t('a11y.attachment');
        return (
            <Fetched path={item.url}>
                {(src) => (
                    <button
                        type="button"
                        class="nlw-media-thumb"
                        data-role="media"
                        onClick={() => (lightbox.value = { url: src, alt })}
                    >
                        <img src={src} alt={alt} />
                    </button>
                )}
            </Fetched>
        );
    }
    if (item.kind === 'voice') {
        return (
            <Fetched path={item.url}>
                {(src) => (
                    <span data-role="media" data-kind="voice">
                        <Player url={src} seconds={item.duration_seconds ?? null} />
                    </span>
                )}
            </Fetched>
        );
    }
    return <Saved path={item.url} item={item} />;
};
