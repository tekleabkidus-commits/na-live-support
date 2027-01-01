/** "248 KB", "1.4 MB" (numbers in the reader's language, Doc 04 §14). */
export function fileSize(bytes: number): string {
    const mb = bytes / (1024 * 1024);
    const [value, unit] = mb >= 1 ? [mb, 'megabyte'] : [Math.max(1, bytes / 1024), 'kilobyte'];
    return new Intl.NumberFormat(document.documentElement.lang || undefined, {
        style: 'unit',
        unit,
        maximumFractionDigits: mb >= 1 ? 1 : 0,
    }).format(value);
}
