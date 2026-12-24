/** "24 Dec, 21:43" in the visitor's own time zone; with the year when it isn't this one. */
export function shortDateTime(iso: string | null): string {
    if (!iso) {
        return '';
    }

    const date = new Date(iso);
    const thisYear = date.getFullYear() === new Date().getFullYear();

    return new Intl.DateTimeFormat('en-GB', {
        day: 'numeric',
        month: 'short',
        year: thisYear ? undefined : 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    }).format(date);
}
