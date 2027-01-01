// The strings arrive from the server as one tree (lang/*/reports_pages.php). This reads one of them by its path and
// fills in the :names, as Laravel does.
export type Copy = Record<string, unknown>;

export type Say = (path: string, fill?: Record<string, string | number>) => string;

export function lookUp(copy: Copy, path: string): unknown {
    let at: unknown = copy;
    for (const part of path.split('.')) {
        if (typeof at !== 'object' || at === null) return undefined;
        at = (at as Record<string, unknown>)[part];
    }
    return at;
}

export function sayer(copy: Copy): Say {
    return (path, fill = {}) => {
        const found = lookUp(copy, path);
        if (typeof found !== 'string') return '';
        // the longest name first, so that :from never eats the start of :from_day
        return Object.keys(fill)
            .sort((a, b) => b.length - a.length)
            .reduce((text, name) => text.replaceAll(':' + name, String(fill[name])), found);
    };
}
