import { usePage } from '@inertiajs/vue3';

/**
 * Does this page show what belongs to a module (Doc 16 FR-12)? The server says which are off in
 * `features`; what it does not mention is shown. Only the drawing depends on it: every door
 * behind it asks for itself.
 */
export function moduleOn(name: string): boolean {
    const features = usePage().props.features as Record<string, boolean> | undefined;
    return features?.[name] !== false;
}
