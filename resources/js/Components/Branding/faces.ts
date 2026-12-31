import { usePage } from '@inertiajs/vue3';

/** The address of a colleague's picture, when the page was given one (R-D10-2). */
export function faceOf(user: string | null | undefined): string | null {
    const faces = usePage().props.faces as Record<string, string> | undefined;
    return user ? (faces?.[user] ?? null) : null;
}
export const initialsOf = (name: string): string =>
    name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0] ?? '')
        .join('');
