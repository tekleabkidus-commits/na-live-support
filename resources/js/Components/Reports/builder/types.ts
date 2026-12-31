import type { PanelType, Tier } from '../types';

// Doc 15 FR-13: a dashboard as the builder holds it. What a widget shows (`spec`) is judged by the server alone.

export interface Spec {
    type: PanelType;
    metrics: string[];
    by?: string[];
    filters?: Record<string, string[]>;
    compare?: string;
    options?: {
        targets?: Band[];
        limit?: number;
        stacked?: boolean;
        sort?: string;
        draw?: string;
    };
    title?: string | null;
}

export interface Band {
    upto: number | null;
    tone: 'good' | 'warning' | 'bad' | 'neutral';
    text: string;
}

/** Columns and rows count from 0. */
export interface Place {
    x: number;
    y: number;
    w: number;
    h: number;
}

export interface Widget extends Place {
    id: string;
    spec: Spec;
}

export interface TvPage {
    name: string;
    widgets: string[];
}

export interface TvSettings {
    rotation_seconds: number;
    refresh_seconds: number;
    high_contrast: boolean;
    reduce_motion: boolean;
    theme: 'dark' | 'light';
    pages: TvPage[];
}

export interface BoardData {
    id: string | null;
    name: string;
    mine: boolean;
    owner: string;
    version: number;
    sharing: 'private' | 'team' | 'tenant';
    team_ids: string[];
    updated_at: string | null;
    widgets: Widget[];
    tv: TvSettings;
}

export interface Ask {
    preset: string;
    from: string;
    to: string;
    compare: string;
    filters?: Record<string, string[]>;
}

export interface Grid {
    columns: number;
    rows: number;
    widgets: number;
    sizes: Record<string, { min: [number, number]; start: [number, number] }>;
    types: Record<string, { tier: string; metrics: number; by: [number, number] }>;
}

/** One entry of the dictionary, as GET /reports/data/dictionary writes it; only what the builder reads. */
export interface Entry {
    key: string;
    label: string;
    full_label: string;
    sentence: string;
    unit: string;
    tier: Tier;
    family: string;
    companions: { key: string; label: string }[];
}

/** What the inspector may show for a widget as it stands: decided on the server, by the registry's own rules. */
export interface Offer {
    first: { key: string; base: string }[];
    more: { key: string; base: string }[];
    ways: { key: string; how: string }[];
    by: string[];
    then_by: string[];
    no_by: boolean;
    filters: string[];
    removable: string[];
    compares: boolean;
    better: 'up' | 'down' | 'none';
}

export interface Audience {
    people: number;
    shut_out: number;
    partly: number;
    widgets: { id: string; people: number }[];
}

export interface Wall {
    id: string;
    label: string;
    dashboard_id: string | null;
    by: string;
    mine: boolean;
    expires_at: string;
    last_seen_at: string | null;
    on_air: boolean;
}

export type FilterNames = Record<string, Record<string, { label: string; deleted: boolean }>>;
