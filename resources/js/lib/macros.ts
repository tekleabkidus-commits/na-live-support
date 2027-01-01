// The ready answers of the reply box (Doc 12 FR-14..FR-16, frame B12-S03): the shapes the doors
// answer with, and the few rules on a text that the palette and the reply box share.

export type MacroAction = { type: string; label: string; allowed: boolean };
export type MacroRow = {
    id: string;
    name: string;
    kind: string; // macro | saved_reply
    scope: string; // personal | team | tenant
    team: string | null;
    actions: MacroAction[];
};
export type MacroOffer = {
    total: number;
    matched: number;
    macros: MacroRow[];
    manage_href: string | null;
};
export type MacroCard = {
    id: string;
    name: string;
    scope: string;
    usage_count: number;
    updated_at: string | null;
    body: string;
    text: string;
    variables: Record<string, string | null>;
    unresolved: string[];
    actions: MacroAction[];
};
/** What a macro did beside its words, as the send door reports it (Doc 12 EC-09). */
export type MacroOutcome = { label: string; outcome: string };
/** A macro whose extra steps go out with the reply that is being written. */
export type InsertedMacro = { id: string; actions: MacroAction[] };

// The send door's own grammar (app/Domain/Macros/MacroGuard.php): what it refuses, this finds.
const PLACEHOLDER = /\{\{\s*([a-z_.]+[a-z0-9_.]*)\s*\}\}/gi;

export function placeholdersIn(text: string): { name: string; start: number; end: number }[] {
    return [...text.matchAll(PLACEHOLDER)].map((match) => ({
        name: match[1] ?? '',
        start: match.index,
        end: match.index + match[0].length,
    }));
}

/** The macro's words in pieces: plain text, a filled value, or a variable with no value here. */
export function previewParts(
    card: Pick<MacroCard, 'body' | 'variables'>,
): { text: string; kind: 'text' | 'value' | 'missing' }[] {
    const parts: { text: string; kind: 'text' | 'value' | 'missing' }[] = [];
    let at = 0;
    for (const one of placeholdersIn(card.body)) {
        if (one.start > at) parts.push({ text: card.body.slice(at, one.start), kind: 'text' });
        const value = card.variables[one.name] ?? null;
        parts.push(
            value === null ? { text: one.name, kind: 'missing' } : { text: value, kind: 'value' },
        );
        at = one.end;
    }
    if (at < card.body.length) parts.push({ text: card.body.slice(at), kind: 'text' });
    return parts;
}

/** "Letters match anywhere in the name": the name in pieces, the matched letters marked. */
export function markLetters(name: string, query: string): { text: string; hit: boolean }[] {
    const letters = [...query.trim().toLowerCase()];
    const out: { text: string; hit: boolean }[] = [];
    let next = 0;
    for (const letter of name) {
        const hit = next < letters.length && letter.toLowerCase() === letters[next];
        if (hit) next += 1;
        const last = out.at(-1);
        if (last && last.hit === hit) last.text += letter;
        else out.push({ text: letter, hit });
    }
    return next === letters.length ? out : [{ text: name, hit: false }];
}

/** The text with the macro's words at the caret (or in place of the selection), and where they end. */
export function insertAt(
    text: string,
    words: string,
    from: number,
    to: number,
): { text: string; start: number; end: number } {
    const start = Math.min(from, text.length);
    return {
        text: text.slice(0, start) + words + text.slice(Math.max(start, to)),
        start,
        end: start + words.length,
    };
}
