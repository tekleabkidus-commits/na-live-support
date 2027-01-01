// The words of the live floor (lang/*/reports_live.php), and times as this board writes them.
import { inject, type InjectionKey } from 'vue';
import { formatDuration, formatInstant, wholeMinutes } from '../format';
import { sayer, type Copy, type Say } from '../shell/words';

export type Words = {
    say: Say;
    /** "31m", "1h 12m": minutes are enough on a floor, seconds only below one minute. */
    time: (seconds: number) => string;
    clock: (iso: string) => string;
    initials: (name: string) => string;
};

export function wordsOf(copy: Copy, timezone: string): Words {
    return {
        say: sayer(copy),
        time: (seconds) => formatDuration(wholeMinutes(seconds)),
        clock: (iso) => formatInstant(iso, 'hour', timezone).split(', ').pop() ?? '',
        initials: (name) =>
            name
                .split(/\s+/)
                .filter(Boolean)
                .slice(0, 2)
                .map((part) => [...part][0] ?? '')
                .join(''),
    };
}

export const WORDS: InjectionKey<Words> = Symbol('the words of the live floor');

export function useWords(): Words {
    const words = inject(WORDS);
    if (!words) throw new Error('the live floor gives its words to everything inside it');
    return words;
}
