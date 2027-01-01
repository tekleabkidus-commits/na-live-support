import type { Panel, PanelType } from '../types';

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
    /** `floor_*`: the two cards that only the live floor's own wall has (WallFloor). */
    type: PanelType | 'floor_queues' | 'floor_people';
}

export interface WallQueue {
    name: string;
    depth: number;
    oldest_wait_seconds: number | null;
    eligible: number;
    online: number;
}

/** What a card on the wall shows: a panel, or the queues of the floor. */
export type WallPanel = Panel & { queues?: WallQueue[]; cap_minutes?: number };
