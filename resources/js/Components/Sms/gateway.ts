// Doc 14 FR-07 — the gateway mapping as the fields of a form, and back. What the form does not know stays as it was.
import { clone } from '../Widgets/shared';

type Node = Record<string, unknown>;
export type Gateway = {
    id: string;
    name: string;
    driver: 'http_generic' | 'smpp_sidecar';
    config: Node;
    has_credential: boolean;
    has_dlr_credentials: boolean;
    signs_reports: boolean;
    way_out: 'open' | 'switched_off' | 'not_listed' | 'unknown';
    sender_id: string | null;
    health: string;
    circuit_state: string;
    active: boolean;
    is_fixture: boolean;
    throughput_per_second: number | null;
};
export type RouteRow = {
    id: string;
    country_prefix: string;
    position: number;
    primary_gateway_id: string;
    fallback_gateway_ids: string[];
    sender_id_override: string | null;
    active: boolean;
};
export type Overlap = { shadowing: string; shadowed: string };
export type NoMatch = { gateway_id: string | null; sends: boolean };
export type Figures = {
    last_minute: number;
    sent: number;
    delivered: number;
    failed: number;
    hours: number[];
    cost?: { amount: string; currency: string }[];
};
export type Preset = { name: string; config: Node };

export type Fields = {
    base_url: string;
    path: string;
    content_type: string;
    to: string;
    text: string;
    sender: string;
    callback: string;
    to_format: string;
    auth_style: string;
    auth_name: string;
    id_path: string;
    error_path: string;
    status_path: string;
    report_id_path: string;
    code_path: string;
    words: { word: string; means: string }[];
    per_second: number | '';
    max_chars: number | '';
    refuse_marker: string;
    probe_path: string;
    inbound_stop: boolean;
    mo_from: string;
    mo_text: string;
    sender_default: string;
    senders: { prefix: string; name: string }[];
    rates: { country_prefix: string; price_per_segment: string; currency: string }[];
};

// PHP writes an empty map as [].
const map = (v: unknown): Node =>
    v && typeof v === 'object' && !Array.isArray(v) ? (v as Node) : {};
const text = (v: unknown, otherwise = ''): string => (typeof v === 'string' ? v : otherwise);

export function toFields(config: Node): Fields {
    const send = map(config.send);
    const names = map(send.fields);
    const auth = map(send.auth);
    const dlr = map(config.dlr);
    const limits = map(config.limits);
    const sender = map(config.sender);
    return {
        base_url: text(config.base_url),
        path: text(send.path, '/send'),
        content_type: text(send.content_type, 'form'),
        to: text(names.to),
        text: text(names.text),
        sender: text(names.sender),
        callback: text(names.callback),
        to_format: text(send.to_format, 'e164'),
        auth_style: text(auth.style, 'none'),
        auth_name: text(auth.style === 'header' ? auth.header : auth.field),
        id_path: text(map(send.response).id_path),
        error_path: text(map(send.response).error_path),
        status_path: text(dlr.status_path),
        report_id_path: text(dlr.id_path),
        code_path: text(dlr.code_path),
        words: Object.entries((dlr.mapping as Node | undefined) ?? {}).map(([word, means]) => ({
            word,
            means: text(means),
        })),
        per_second:
            typeof limits.throughput_per_second === 'number' ? limits.throughput_per_second : 1,
        max_chars: typeof limits.max_chars === 'number' ? limits.max_chars : '',
        refuse_marker: text(limits.refuse_marker),
        probe_path: text(map(config.health).probe_path),
        inbound_stop: map(config.capabilities).inbound_stop === true,
        mo_from: text(dlr.mo_from_key),
        mo_text: text(dlr.mo_text_key),
        sender_default: text(sender.default),
        senders: Object.entries(map(sender.per_country)).map(([prefix, name]) => ({
            prefix,
            name: text(name),
        })),
        rates: ((config.rate_card as Fields['rates'] | undefined) ?? []).map((r) => ({
            country_prefix: r.country_prefix,
            price_per_segment: String(r.price_per_segment),
            currency: r.currency,
        })),
    };
}

/** An empty field leaves the mapping; an empty row of a list is not a row. */
export function toConfig(base: Node, f: Fields, driver: Gateway['driver'], prices: boolean): Node {
    const c = clone(base);
    const put = (section: string, values: Node): Node => {
        const node = map(c[section]);
        for (const [key, value] of Object.entries(values)) {
            if (value === '' || value === undefined) delete node[key];
            else node[key] = typeof value === 'string' ? value.trim() : value;
        }
        c[section] = node;
        return node;
    };
    const pairs = (rows: [string, string][]): Record<string, string> =>
        Object.fromEntries(
            rows
                .map(([k, v]): [string, string] => [k.trim(), v.trim()])
                .filter(([k, v]) => k !== '' || v !== ''),
        );

    c.base_url = f.base_url.trim().replace(/\/+$/, '');
    put('limits', { throughput_per_second: f.per_second, max_chars: f.max_chars });
    put('sender', { per_country: pairs(f.senders.map((s) => [s.prefix, s.name])) });
    (c.sender as Node).default = f.sender_default.trim() || null;
    put('capabilities', { inbound_stop: f.inbound_stop });
    if (prices)
        c.rate_card = f.rates
            .map((r) => ({
                country_prefix: r.country_prefix.trim(),
                price_per_segment: r.price_per_segment.trim(),
                currency: r.currency.trim().toUpperCase(),
            }))
            .filter((r) => r.country_prefix !== '' || r.price_per_segment !== '');
    if (driver === 'smpp_sidecar') return c;

    const send = put('send', {
        path: f.path,
        method: 'POST',
        content_type: f.content_type,
        to_format: f.to_format,
    });
    send.fields = {
        ...map(send.fields),
        ...{ to: f.to.trim(), text: f.text.trim() },
        sender: f.sender.trim() || undefined,
        callback: f.callback.trim() || undefined,
    };
    send.auth = {
        style: f.auth_style,
        field: f.auth_style === 'form_field' ? f.auth_name.trim() : undefined,
        header: f.auth_style === 'header' ? f.auth_name.trim() : undefined,
    };
    send.response = {
        ...map(send.response),
        id_path: f.id_path.trim() || undefined,
        error_path: f.error_path.trim() || undefined,
    };
    put('dlr', {
        status_path: f.status_path,
        id_path: f.report_id_path,
        code_path: f.code_path,
        mo_from_key: f.mo_from,
        mo_text_key: f.mo_text,
        mapping: pairs(f.words.map((w) => [w.word, w.means])),
    });
    put('limits', { refuse_marker: f.refuse_marker });
    put('health', { probe_path: f.probe_path });
    return c;
}

/** The refusal of a door: the field it is about, if it names one, and the sentence to show. */
export function refusalOf(r: { status: number; json: Node }): { field: string; detail: string } {
    const errors = (r.json.errors ?? {}) as Record<string, string[]>;
    return { field: errors.field?.[0] ?? '', detail: text(r.json.detail, String(r.status)) };
}
