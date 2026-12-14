import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/**
 * True while an Inertia GET visit (page change, filter, range, pagination) is in flight.
 */
export function useIsNavigating(): boolean {
    const [isNavigating, setIsNavigating] = useState(false);

    useEffect(() => {
        const removeStart = router.on('start', (event) => {
            const { method, prefetch } = event.detail.visit;

            if (method === 'get' && !prefetch) {
                setIsNavigating(true);
            }
        });
        const removeFinish = router.on('finish', () => setIsNavigating(false));

        return () => {
            removeStart();
            removeFinish();
        };
    }, []);

    return isNavigating;
}
