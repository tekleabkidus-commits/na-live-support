// Doc 16 BR-03: what a text becomes, before anybody else reads it. Nothing typed is ever handed to
// the browser as markup: a text is cut into pieces, and a piece is words, a filled-in place or a link.
export interface Piece {
    text: string;
    filled: boolean;
    bold: boolean;
    slant: boolean;
    link: boolean;
}

/** "{1} one|[2,*] many" and "one|many" => each form on its own, without the marks. */
export function forms(value: string, counted: boolean): string[] {
    if (!counted) return [value];
    return value.split('|').map((form) => form.replace(/^\s*(\{\d+\}|\[\d+,(\d+|\*)\])\s*/, ''));
}

const PART =
    /(<\/?(?:b|strong|i|em|a)\b[^>]*>|<br\s*\/?>)|(?<![\w:]):([a-z][a-z0-9_]*)|\{\{\s*(\w+)\s*\}\}/gi;

export function pieces(value: string, rich: boolean): Piece[] {
    const out: Piece[] = [];
    const now = { bold: false, slant: false, link: false };
    const add = (text: string, filled = false): void => {
        if (text !== '') out.push({ text, filled, ...now });
    };
    let at = 0;
    for (const found of value.matchAll(PART)) {
        const [whole, tag, name, field] = found;
        if (tag !== undefined && !rich) continue;
        add(value.slice(at, found.index));
        at = found.index + whole.length;
        if (tag === undefined) {
            add((name ?? field ?? '').replace(/_/g, ' '), true);
            continue;
        }
        const opens = !tag.startsWith('</');
        const word = tag.replace(/[</>]/g, '').trim().split(/\s/)[0]?.toLowerCase();
        if (word === 'br') add('\n');
        else if (word === 'a') now.link = opens;
        else if (word === 'b' || word === 'strong') now.bold = opens;
        else now.slant = opens;
    }
    add(value.slice(at));
    return out;
}
