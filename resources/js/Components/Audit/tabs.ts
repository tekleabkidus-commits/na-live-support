import { copy, type Copy } from './audit';
import type { Tab } from './AuditShell.vue';

export function auditTabs(t: Copy, can: Record<string, boolean>): Tab[] {
    const s = copy(t, 'shell');
    return ['log', 'investigations', 'holds', 'exports', 'integrity']
        .filter((key) => key !== 'exports' || can['audit.export'])
        .map((key) => ({ key, href: '/admin/audit/' + key, label: s('tab_' + key) }));
}
