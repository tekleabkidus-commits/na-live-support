// Doc 08 FR-01's last step: a customer nobody has named is "Customer #short-id".
export function customerLabel(
    name: string | null | undefined,
    customerId: string | null | undefined,
    noName: string | undefined,
): string {
    if (name) return name;
    return customerId ? (noName ?? '').replace(':short', customerId.slice(-4)) : '';
}
