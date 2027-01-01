// The shapes of a look as the server sends them (App\Domain\Branding): one place, so that no
// component of the editor guesses a field.
export type LangTexts = Record<string, string>;
export interface FooterLink {
    label: LangTexts;
    url: string;
}
export interface Sender {
    name: string;
    address: string;
}
export type Purpose = 'auth' | 'notifications' | 'reports';
export interface Theme {
    company_name: string;
    product_name: string;
    logo_light: string | null;
    logo_dark: string | null;
    favicon: string | null;
    colors: { primary: string; accent: string; surface: string };
    font: string;
    login: {
        background: 'color' | 'image';
        color: string;
        image: string | null;
        scrim: number;
        welcome: LangTexts;
    };
    email: { address: LangTexts; legal: LangTexts };
    copyright: LangTexts;
    links: FooterLink[];
    senders: Record<Purpose, Sender>;
}
/** What a page says about the company in one language. */
export interface Facts {
    product: string;
    company: string;
    logo: { light: string; dark: string } | null;
    links: { label: string; url: string }[];
    copyright: string;
    login: {
        background: string;
        color: string;
        image: string | null;
        scrim: number;
        welcome: string;
    };
}
export interface Tokens {
    light: Record<string, string>;
    dark: Record<string, string>;
    font: string;
}
export interface Finding {
    group: string;
    tab: string;
    field: string;
    title: string;
    body: string;
    fix: { label: string; path: string; value: unknown } | null;
}
export interface Pair {
    key: string;
    theme: 'light' | 'dark';
    fg: string;
    bg: string;
    ratio: number;
    needs: number;
    passes: boolean;
    token: string | null;
}
export interface Region {
    key: string;
    screen: 'computer' | 'phone';
    ratio: number;
    passes: boolean;
}
export interface Report {
    failures: Finding[];
    warnings: Finding[];
    groups: { key: string; label: string; note: string; passes: boolean }[];
    pairs: Pair[];
    regions: Region[];
}
export interface Desk {
    exists: boolean;
    id: string;
    revision: number;
    base: number;
    changes: string[];
    saved: string | null;
    saved_by: string | null;
    holder: string | null;
    since: string | null;
    mine: boolean;
    held: boolean;
}
export interface Picture {
    id: string;
    kind: string;
    name: string;
    mime: string;
    size: number;
    width: number | null;
    height: number | null;
    stripped: string[];
    url: string;
    warning: string | null;
}
export interface Draft {
    theme: Theme;
    desk: Desk;
    changed: string;
    report: Report | null;
    tokens: Tokens;
    assets: Record<string, Picture>;
    facts: Record<string, Facts>;
    pending: import('../Settings/PendingList.vue').Pending[];
}
export interface Version {
    version: number;
    kind: string;
    at: string;
    by: string | null;
    what: string;
}
export interface Language {
    code: string;
    name: string;
    customers: boolean;
}
/** What every shared prop `brand` carries: the facts in the reader's language, and what is going on around them. */
export interface Brand extends Facts {
    version: number;
    preview: boolean;
    away: { text: string; since: string } | null;
    swap: { text: string; ok: string } | null;
}

/** The host of an address as a person has to read it, or nothing when it is no address. */
export function hostOf(url: string): string {
    try {
        return new URL(url).host;
    } catch {
        return '';
    }
}
