// Doc 17: the menu's audit and privacy rows, sent finished by the server (ComplianceNav.php).
import { computed, type ComputedRef } from 'vue';
import { usePage } from '@inertiajs/vue3';

export type NavRow = { key: string; href: string; label: string };

export function useComplianceNav(): ComputedRef<NavRow[]> {
    const page = usePage<{ compliance_nav?: NavRow[] }>();
    return computed(() => page.props.compliance_nav ?? []);
}
