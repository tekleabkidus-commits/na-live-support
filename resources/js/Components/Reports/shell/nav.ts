// The links of the report area, finished by the server for this person (App\Support\Rbac\ReportNav); null = no right to it.
import { computed, type ComputedRef } from 'vue';
import { usePage } from '@inertiajs/vue3';

export type ReportLink = { key: string; href: string; label: string };
export type ReportNav = {
    entry: { href: string; label: string };
    back?: { href: string; label: string } | null;
    groups?: { key: string; label: string; links: ReportLink[] }[];
};

export function useReportNav(): ComputedRef<ReportNav | null> {
    const page = usePage<{ report_nav?: ReportNav | null }>();
    return computed(() => page.props.report_nav ?? null);
}
