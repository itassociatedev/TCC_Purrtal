import { useEffect, useState } from 'react';
import { connectionState, onConnection, SIGNED_OUT } from '@/Utils/connection.mjs';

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

    // The login ended while a form was open. Back from signing in, in the other tab, it tells to save again.
    const [login, setLogin] = useState(null);
    useEffect(() => {
        const ended = () => setLogin('ended');
        window.addEventListener('signed-out', ended);
        return () => window.removeEventListener('signed-out', ended);
    }, []);
    useEffect(() => {
        if (login === 'back') {
            const timer = setTimeout(() => setLogin(null), 6000);
            return () => clearTimeout(timer);
        }
        if (login !== 'ended') return undefined;
        const check = () => window.axios.get('/signed-in', { background: true }).then(({ data }) => { if (data?.signed_in) setLogin('back'); }).catch(() => {});
        window.addEventListener('focus', check);
        return () => window.removeEventListener('focus', check);
    }, [login]);

    return (
        <>
        {login && (
            <div role="alert" className={`fixed inset-x-3 top-3 z-[120] mx-auto flex max-w-xl flex-wrap items-center gap-3 rounded-lg border p-4 text-sm font-semibold shadow-lg ${login === 'back' ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-amber-300 bg-amber-50 text-amber-950'}`}>
                <p className="min-w-0 flex-1 basis-60">{login === 'back' ? 'You are signed in again. Press save once more.' : SIGNED_OUT}</p>
                {login === 'ended' && <a href="/login" target="_blank" rel="noopener" className="inline-flex min-h-[2.75rem] items-center rounded-md bg-indigo-600 px-4 text-xs font-black text-white hover:bg-indigo-700">Sign in</a>}
                {login === 'ended' && <button type="button" onClick={() => setLogin(null)} className="min-h-[2.75rem] px-2 text-xs font-bold underline">Close</button>}
            </div>
        )}
        <div role="status" className="pointer-events-none fixed inset-x-0 top-2 z-[110] flex justify-center px-3">
            {shown && (
                <p className={`rounded-full border px-4 py-2 text-center text-sm font-medium shadow-lg ${shown === 'back' ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-amber-200 bg-amber-50 text-amber-900'}`}>
                    {WORDS[shown]}
                </p>
            )}
        </div>
        </>
    );
}
