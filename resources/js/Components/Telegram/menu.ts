// The menu designer's data (Doc 05 FR-27): one layout, a label for each language, and what each
// button opens. `uid` is the page's own: it keeps a button the same element while it moves.
export type Target = { type: string; ref: string | null };
export type MenuButton = {
    uid: number;
    label: string;
    label_am: string | null;
    target: Target | null;
};
export type MenuRow = { uid: number; buttons: MenuButton[] };
export type SentRow = { buttons: Omit<MenuButton, 'uid'>[] };
export type Option = { ref: string; name: string; name_am: string | null };
export type Options = { kb_category: Option[]; kb_article: Option[]; form: Option[] };
export type Version = {
    version: number;
    note: string | null;
    by: string | null;
    at: string;
    buttons: number;
    live: boolean;
};
export type Language = 'en' | 'am';
/** What the bot itself writes above the menu, and under its numbered form. */
export type BotLines = Record<Language, { above: string; below: string }>;

/** FR-27's five, as the screen names them; the knowledge base is stored as a topic or an article. */
export const KINDS = ['kb_flow', 'form', 'ai_chat', 'human_handoff', 'url'] as const;
export type Kind = (typeof KINDS)[number];

let last = 0;
export const uid = (): number => (last += 1);

export const toPage = (rows: SentRow[]): MenuRow[] =>
    rows.map((row) => ({
        uid: uid(),
        buttons: row.buttons.map((b) => ({
            uid: uid(),
            label: b.label,
            label_am: b.label_am,
            target: b.target ? { ...b.target } : null,
        })),
    }));

export const toSend = (rows: MenuRow[]): SentRow[] =>
    rows.map((row) => ({
        buttons: row.buttons.map((b) => ({
            label: b.label.trim(),
            label_am: b.label_am?.trim() || null,
            target: b.target,
        })),
    }));

export const kindOf = (target: Target | null): Kind | null => {
    if (!target) return null;
    return target.type === 'kb_category' || target.type === 'kb_article'
        ? 'kb_flow'
        : (target.type as Kind);
};

export const isTranslated = (button: MenuButton): boolean => !!button.label_am?.trim();

/** What a customer of this language reads: a missing Amharic label is the English one (C-08). */
export const shown = (button: MenuButton, language: Language): string =>
    language === 'am' && isTranslated(button) ? (button.label_am ?? '') : button.label;

export function optionOf(target: Target | null, options: Options): Option | null {
    if (!target?.ref || !(target.type in options)) return null;
    return options[target.type as keyof Options].find((o) => o.ref === target.ref) ?? null;
}
