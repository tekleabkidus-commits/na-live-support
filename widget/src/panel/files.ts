/*
 * The files of a chat and the pictures of an article (Doc 13 FR-16, FR-18). An <img>, an <audio> and a link cannot
 * say who asks, and the doors want to know: the key in `X-Tenant-Key`, the visitor in `X-Visitor-Token`. So the
 * panel fetches a file like everything else and shows what it got from a `blob:` address of its own.
 */
import { useEffect, useState } from 'preact/hooks';
import type { WidgetApi } from './api';

let api: WidgetApi | null = null;
export function filesComeFrom(doors: WidgetApi): void {
    api = doors;
}

/** What is here already: a list that is drawn again fetches nothing twice. */
const here = new Map<string, Promise<string | null>>();

function fetched(path: string): Promise<string | null> {
    let file = here.get(path);
    if (!file) {
        file = (api?.file(path) ?? Promise.resolve(null)).then((blob) => {
            if (blob) return URL.createObjectURL(blob);
            here.delete(path); // the next try asks again
            return null;
        });
        here.set(path, file);
    }
    return file;
}

/** The address to show a file from: undefined while it is on its way, null when it did not come. */
export function useFile(path: string): { src: string | null | undefined; again: () => void } {
    const [src, setSrc] = useState<string | null | undefined>(undefined);
    const [tries, setTries] = useState(0);
    useEffect(() => {
        let gone = false;
        setSrc(undefined);
        void fetched(path).then((url) => {
            if (!gone) setSrc(url);
        });
        return () => {
            gone = true;
        };
    }, [path, tries]);
    return { src, again: () => setTries(tries + 1) };
}

/** Saves a file under its own name. It is never opened in the frame, whatever its type says (Doc 04 SEC-01). */
export async function save(path: string, name: string): Promise<boolean> {
    const blob = await api?.file(path);
    if (!blob) return false;
    const url = URL.createObjectURL(new Blob([blob], { type: 'application/octet-stream' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = name;
    link.click();
    window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
    return true;
}
