import { useEffect, useState } from 'react';
import { connectionState, onConnection } from '@/Utils/connection.mjs';

const WORDS = {
    offline: 'You are offline. Keep this page open: what you typed stays, and it continues when you are back.',
    retrying: 'The connection dropped. Trying again…',
    slow: 'Slow connection. Still working…',
    back: 'Connected again.',
};

/** Says what is going on when the internet is slow or gone. */
export default function ConnectionNotice() {
    const [shown, setShown] = useState(() => (connectionState() === 'ok' ? null : connectionState()));

    useEffect(() => onConnection(next => setShown(before => {
        if (next !== 'ok') return next;
        return before === 'offline' || before === 'retrying' ? 'back' : null;
    })), []);
    useEffect(() => {
        if (shown !== 'back') return undefined;
        const timer = setTimeout(() => setShown(null), 2500);
        return () => clearTimeout(timer);
    }, [shown]);

    return (
        <div role="status" className="pointer-events-none fixed inset-x-0 top-2 z-[110] flex justify-center px-3">
            {shown && (
                <p className={`rounded-full border px-4 py-2 text-center text-sm font-medium shadow-lg ${shown === 'back' ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-amber-200 bg-amber-50 text-amber-900'}`}>
                    {WORDS[shown]}
                </p>
            )}
        </div>
    );
}
