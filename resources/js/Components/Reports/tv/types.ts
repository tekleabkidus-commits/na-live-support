import type { PanelType } from '../types';

/** What a wall is told about itself (TvController::describe). */
export interface WallView {
    name: string;
    scope: string;
    timezone: string;
    version: number;
    rotation_seconds: number;
    refresh_seconds: number;
    high_contrast: boolean;
    reduce_motion: boolean;
    theme: 'dark' | 'light';
    range: { preset: string; from: string; to: string };
    pages: { name: string; widgets: WallWidget[] }[];
}

export interface WallWidget {
    id: string;
    x: number;
    y: number;
    w: number;
    h: number;
    type: PanelType;
}
