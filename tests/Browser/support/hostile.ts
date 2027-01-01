import type { Frame, Page } from '@playwright/test';

/** What the hostile sweep looks for on a page (Doc 16 T-08). */
export const TEST_LANGUAGE = { 'X-Test-Language': '1' };

/** Every text value in an answer of the server: what a page may show without a translation. */
export function values(of: unknown, into: Set<string>): void {
    if (typeof of === 'string') {
        if (!of.includes('⟦')) for (const word of of.match(/\p{L}{3,}/gu) ?? []) into.add(word);
    } else if (Array.isArray(of)) of.forEach((v) => values(v, into));
    else if (of !== null && typeof of === 'object') {
        for (const [key, v] of Object.entries(of)) {
            // Names of permissions, settings and fields stand in keys as often as in values.
            if (/[._]/.test(key)) values(key, into);
            values(v, into);
        }
    }
}

/** What the browser writes itself (months, days, units of time), and names of keys on a keyboard. */
const BROWSER_WORDS =
    /^(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec|January|February|March|April|June|July|August|September|October|November|December|Mon|Tue|Wed|Thu|Fri|Sat|Sun|Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday|UTC|GMT|EAT|now|yesterday|today|tomorrow|ago|seconds?|minutes?|hours?|days?|weeks?|months?|sec|min|hrs?|Esc|Enter|Space|Home|End|Tab|Shift|Alt|Ctrl)$/i;

export async function faults(page: Page | Frame, data: Set<string>): Promise<string[]> {
    const found = await page.evaluate(() => {
        const texts: string[] = [];
        const room: string[] = [];
        const colors: Record<string, string> = {};
        const name = (e: Element): string =>
            e.tagName.toLowerCase() +
            (e.getAttribute('data-testid') ? `[${e.getAttribute('data-testid')}]` : '') +
            (typeof e.className === 'string' && e.className
                ? '.' + e.className.trim().split(/\s+/).slice(0, 3).join('.')
                : '');
        const own = (e: Element): string =>
            [...e.childNodes]
                .filter((n) => n.nodeType === Node.TEXT_NODE)
                .map((n) => n.textContent ?? '')
                .join(' ')
                .trim();

        const wide = document.documentElement.clientWidth;
        if (document.documentElement.scrollWidth > wide + 1) {
            const widest = [...document.querySelectorAll('body *')]
                .filter((e) => e.getBoundingClientRect().right > wide + 1)
                .filter((e) => {
                    for (let p = e.parentElement; p && p !== document.body; p = p.parentElement) {
                        if (getComputedStyle(p).overflowX !== 'visible') return false;
                    }
                    return true;
                })
                .slice(-2)
                .map(name);
            room.push(`the page can be pushed sideways: ${widest.join(', ')}`);
        }

        const probe = document.createElement('i');
        document.body.append(probe);
        const canvas = document.createElement('canvas').getContext('2d', {
            willReadFrequently: true,
        })!;
        const rgb = (color: string): number[] => {
            canvas.clearRect(0, 0, 1, 1);
            canvas.fillStyle = color;
            canvas.fillRect(0, 0, 1, 1);
            return [...canvas.getImageData(0, 0, 1, 1).data];
        };
        /** A color somebody chose, not a grey: its parts, or null. */
        const strong = (color: string): number[] | null => {
            const [r = 0, g = 0, b = 0, a = 0] = rgb(color);
            return a < 60 || Math.max(r, g, b) - Math.min(r, g, b) < 60 ? null : [r, g, b];
        };
        const tokens: number[][] = [];
        const greys: number[][] = [
            [255, 255, 255],
            [0, 0, 0],
        ];
        for (const sheet of document.styleSheets) {
            let rules: CSSRuleList;
            try {
                rules = sheet.cssRules;
            } catch {
                continue;
            }
            for (const rule of rules) {
                if (!(rule instanceof CSSStyleRule)) continue;
                for (const property of rule.style) {
                    if (!property.startsWith('--ds-')) continue;
                    probe.style.color = `var(${property})`;
                    const color = getComputedStyle(probe).color;
                    const chosen = strong(color);
                    if (chosen) tokens.push(chosen);
                    else if ((rgb(color)[3] ?? 0) > 250) greys.push(rgb(color).slice(0, 3));
                }
            }
        }
        probe.remove();
        // A token itself, or a token mixed with one of the greys: how far is the color from the line between them?
        const belongs = (c: number[]): boolean =>
            tokens.some((t) =>
                greys.some((n) => {
                    const way = t.map((v, i) => v - n[i]!);
                    const from = c.map((v, i) => v - n[i]!);
                    const length = way.reduce((sum, v) => sum + v * v, 0) || 1;
                    const at = way.reduce((sum, v, i) => sum + v * from[i]!, 0) / length;
                    const part = Math.min(1, Math.max(0, at));
                    return Math.hypot(...from.map((v, i) => v - part * way[i]!)) <= 12;
                }),
            );

        for (const e of document.querySelectorAll<HTMLElement>('body *')) {
            if (e.closest('script, style, noscript, iframe, [data-sweep-skip]')) continue;
            const box = e.getBoundingClientRect();
            if (!e.checkVisibility({ opacityProperty: true, visibilityProperty: true })) continue;
            const said = own(e);
            const style = getComputedStyle(e);
            const seen = box.width > 2 && box.height > 2;
            // What stands in <code> is a name in the program, the same in every language.
            if (said && !e.closest('code')) texts.push(said);
            for (const a of ['aria-label', 'title', 'placeholder', 'alt']) {
                const v = e.getAttribute(a);
                if (v) texts.push(v);
            }
            if (!seen) continue;
            if (
                said &&
                ['hidden', 'clip'].includes(style.overflowX) &&
                style.textOverflow !== 'ellipsis' &&
                style.webkitLineClamp === 'none' &&
                e.scrollWidth > e.clientWidth + 1
            ) {
                room.push(`cut off: ${name(e)} "${said.slice(0, 40)}"`);
            }
            const shown: [string, string][] = [['background', style.backgroundColor]];
            if (said) shown.push(['text', style.color]);
            if (parseFloat(style.borderTopWidth) > 0) shown.push(['line', style.borderTopColor]);
            for (const [what, color] of shown) {
                const chosen = strong(color);
                if (chosen && !belongs(chosen)) {
                    colors[`${what} ${color}`] ??= name(e);
                }
            }
        }

        // The same page for a language that runs from right to left.
        document.documentElement.dir = 'rtl';
        if (document.documentElement.scrollWidth > document.documentElement.clientWidth + 1) {
            room.push('the page can be pushed sideways when it runs from right to left');
        }
        document.documentElement.dir = 'ltr';
        return {
            texts,
            room,
            colors: Object.entries(colors).map(([c, where]) => `no token has it: ${c} on ${where}`),
        };
    });

    const bare = new Set<string>();
    for (const text of found.texts) {
        // A web address is the same in every language.
        // The names of rights, settings, files of the build and addresses, and of languages in the language itself, are the same everywhere.
        // One text inside another: from the inside out.
        let rest = text.replace(
            /https?:\/\/\S+|[\w-]+(\.[\w-]+)*\.(js|css)\b|[a-z_]+(\.[a-z_]+)+|[a-z0-9]+(-[a-z0-9]+){2,}|^(English|አማርኛ)$/g,
            ' ',
        );
        rest = rest.replace(/\bthis (minute|hour)\b/g, ' '); // what Intl says for "0 minutes ago"
        for (let was = ''; was !== rest;) {
            was = rest;
            rest = rest.replace(/⟦[^⟦⟧]*⟧/g, ' ');
        }
        const words = (rest.match(/\p{L}{3,}/gu) ?? []).filter(
            // Every English word of the made-up language has at least one accent: also half a text is known by it.
            (w) => !data.has(w) && !BROWSER_WORDS.test(w) && !/[áçëîñöšúýžłåðøש]/iu.test(w),
        );
        if (words.length > 0) {
            bare.add(`from no language file: "${words.join(' ')}" in "${text.slice(0, 60)}"`);
        }
    }
    return [...bare, ...found.colors, ...new Set(found.room)];
}
