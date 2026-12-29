import { useEffect, useRef } from 'react';
import { router, usePage } from '@inertiajs/react';
import { follow, settle, watchUse } from '@/Utils/live.mjs';

/** Runs refresh when others saved something in these topics. It returns true once the page has the new data. */
export default function useLive(topics, refresh, blocked = () => false) {
    const { live } = usePage().props;
    const latest = useRef({});
    latest.current = { refresh, blocked };
    const following = useRef(null);
    useEffect(() => {
        if (!live) return undefined;
        watchUse();
        following.current = follow(topics, live, (...all) => latest.current.refresh(...all), () => latest.current.blocked());
        return () => following.current.stop();
    }, []);
    useEffect(() => { following.current?.has(live); }, [live]);
}

/** Asks the server for these props of the open page only. Nothing on the page closes, scrolls or loses its text. */
export const reloadProps = only => new Promise(resolve => {
    let done = false;
    router.reload({
        only,
        showProgress: false,
        onSuccess: () => { done = true; settle(); },
        onFinish: () => resolve(done),
    });
});

/** For pages whose lists come with the page itself. */
export function useLiveProps(topics, only, blocked) {
    useLive(topics, () => reloadProps(only), blocked);
}
