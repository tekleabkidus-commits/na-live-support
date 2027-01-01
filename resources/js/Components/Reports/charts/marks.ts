// The six markers of the chart set as shapes, so that they are the same on every device (a glyph depends on the font).

/** The outline of marker `slot` round x, y with a reach of r. The order is ● ▲ ■ ◆ ✚ ✖. */
export function markPath(slot: number, x: number, y: number, r: number): string {
    const p = (dx: number, dy: number): string =>
        `${(x + dx * r).toFixed(2)},${(y + dy * r).toFixed(2)}`;
    switch (slot) {
        case 1:
            return `M${p(0, -1.1)}L${p(1.05, 0.85)}L${p(-1.05, 0.85)}Z`;
        case 2:
            return `M${p(-0.9, -0.9)}L${p(0.9, -0.9)}L${p(0.9, 0.9)}L${p(-0.9, 0.9)}Z`;
        case 3:
            return `M${p(0, -1.25)}L${p(1.25, 0)}L${p(0, 1.25)}L${p(-1.25, 0)}Z`;
        case 4:
            return cross(p, 0);
        case 5:
            return cross(p, Math.PI / 4);
        default:
            return `M${p(-1, 0)}A${r},${r} 0 1 0 ${p(1, 0)}A${r},${r} 0 1 0 ${p(-1, 0)}Z`;
    }
}

function cross(p: (dx: number, dy: number) => string, turn: number): string {
    const a = 0.38;
    const b = 1.2;
    const corners: [number, number][] = [
        [-a, -b],
        [a, -b],
        [a, -a],
        [b, -a],
        [b, a],
        [a, a],
        [a, b],
        [-a, b],
        [-a, a],
        [-b, a],
        [-b, -a],
        [-a, -a],
    ];
    return `M${corners
        .map(([x, y]) =>
            p(x * Math.cos(turn) - y * Math.sin(turn), x * Math.sin(turn) + y * Math.cos(turn)),
        )
        .join('L')}Z`;
}

/** The dash of a line, one per slot: the pattern of the ramp for a thing that has no area. */
export const DASHES = ['', '6 4', '2 3', '9 3 2 3', '4 2', '12 4'] as const;
