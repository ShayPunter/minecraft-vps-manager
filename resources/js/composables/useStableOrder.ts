import { computed } from 'vue';
import type { ComputedRef } from 'vue';

/**
 * The server sorts its lists by state (#6740), and every check brings a freshly sorted one.
 * Keep the order the page was opened with, so cards don't jump away under someone's finger.
 * New ones go last.
 */
export function useStableOrder<T extends { id: number }>(
    items: () => readonly T[],
): ComputedRef<T[]> {
    const order = new Map<number, number>();

    return computed(() => {
        for (const { id } of items()) {
            if (!order.has(id)) {
                order.set(id, order.size);
            }
        }

        return [...items()].sort((a, b) => order.get(a.id)! - order.get(b.id)!);
    });
}
