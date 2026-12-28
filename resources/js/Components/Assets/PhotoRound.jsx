import { useEffect, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/react';
import AssetImageSourceButtons from '@/Pages/Admin/AssetImageSourceButtons';
import { again, mark, placeInRound, SKIPPED } from '@/Utils/photoRound.mjs';

const place = asset => [asset.branch, asset.area].filter(Boolean).join(' · ');
const primary = 'min-h-[3rem] rounded-md bg-indigo-600 px-4 py-3 text-sm font-bold text-white hover:bg-indigo-700 disabled:opacity-50';
const secondary = 'min-h-[3rem] rounded-md border border-gray-300 bg-white px-4 py-3 text-sm font-bold text-gray-700 hover:bg-gray-50 disabled:opacity-50';

/** Browsers give a page the live camera only on https. Elsewhere the phone's own camera app opens instead. */
const canShowCamera = () => Boolean(window.isSecureContext && navigator.mediaDevices?.getUserMedia);

/** The live picture, while `on`. The camera stays open between assets, so the next one is ready at once. */
function useCamera(on) {
    const video = useRef(null);
    const [state, setState] = useState(() => (canShowCamera() ? 'starting' : 'none'));
    const [attempt, setAttempt] = useState(0);
    const usable = on && state !== 'none';

    useEffect(() => {
        if (!usable) return undefined;
        setState('starting');
        let stream;
        let closed = false;
        navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 2560 }, height: { ideal: 1920 } } }).then(async opened => {
            stream = opened;
            if (closed) { stream.getTracks().forEach(track => track.stop()); return; }
            stream.getVideoTracks()[0].addEventListener('ended', () => { if (!closed) { setState('starting'); setAttempt(number => number + 1); } });
            video.current.srcObject = stream;
            await video.current.play();
            if (!closed) setState('on');
        }).catch(() => { if (!closed) setState('none'); });
        return () => { closed = true; stream?.getTracks().forEach(track => track.stop()); };
    }, [usable, attempt]);

    const take = async () => {
        const canvas = document.createElement('canvas');
        canvas.width = video.current.videoWidth;
        canvas.height = video.current.videoHeight;
        canvas.getContext('2d').drawImage(video.current, 0, 0);
        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.85));
        return blob && new File([blob], 'asset.jpg', { type: 'image/jpeg' });
    };
    return { video, state, take };
}

function AssetName({ asset, label, light = false }) {
    return (
        <div aria-live="polite">
            <p className={`text-sm font-bold ${light ? '' : 'text-indigo-700'}`}>{label}</p>
            <p className={`break-words text-2xl font-black leading-tight ${light ? '' : 'text-gray-900'}`}>{asset.name}</p>
            <p className={`mt-1 break-words font-mono text-xl font-bold ${light ? '' : 'text-gray-900'}`}>{asset.asset_tag}</p>
            {place(asset) && <p className={`mt-1 text-sm ${light ? '' : 'text-gray-500'}`}>{place(asset)}</p>}
        </div>
    );
}

/** What the phone still has to send, in one line. */
export function sendingText({ photos, signedOut, waiting }) {
    const count = photos.filter(photo => photo.state !== 'refused').length;
    if (!count) return '';
    const what = `${count} ${count === 1 ? 'photo' : 'photos'}`;
    if (signedOut) return `${what} not sent yet. Sign in again to send ${count === 1 ? 'it' : 'them'}.`;
    return waiting ? `${what} waiting for a better connection.` : `Sending ${what}…`;
}

/** Photos the server did not accept, with what to do about them. */
export function RefusedPhotos({ photos, onRetry, onRetake, onReturn, onRemove }) {
    const refused = photos.filter(photo => photo.state === 'refused');
    if (!refused.length) return null;
    return (
        <section className="rounded-lg border border-amber-200 bg-amber-50 p-4">
            <h3 className="text-sm font-black text-amber-900">Not saved ({refused.length})</h3>
            <ul className="mt-2 space-y-3">
                {refused.map(photo => (
                    <li key={photo.key} className="text-sm text-amber-900">
                        <span className="block break-words font-bold">{photo.asset.name} <span className="font-mono">{photo.asset.asset_tag}</span></span>
                        <span className="block">{photo.reason}</span>
                        <span className="flex flex-wrap gap-x-5">
                            <button type="button" onClick={() => onRetry(photo)} className="min-h-[2.75rem] font-bold underline">Send again</button>
                            <button type="button" onClick={() => onRetake(photo)} className="min-h-[2.75rem] font-bold underline">Take again</button>
                            {onReturn && <button type="button" onClick={() => onReturn(photo)} className="min-h-[2.75rem] font-bold underline">Choose another asset</button>}
                            <button type="button" onClick={() => onRemove(photo)} className="min-h-[2.75rem] font-bold underline">Remove photo</button>
                        </span>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function Summary({ round, queue, sending, onChange, onRetake, onFinish }) {
    const { taken, skipped } = placeInRound(round);
    // The IT Supervisor's and a delegate's own photos are on the asset at once.
    const direct = Boolean(usePage().props.auth?.user?.asset_access?.savesOwnPhotos);
    const status = asset => {
        const key = round.done[asset.id];
        if (sending.sent.some(photo => photo.key === key)) return 'Sent';
        const photo = sending.photos.find(one => one.key === key);
        if (!photo) return 'Photo missing';
        return { waiting: 'Waiting', sending: 'Sending…', refused: 'Not saved' }[photo.state];
    };
    const sent = taken.filter(asset => status(asset) === 'Sent').length;
    const missing = taken.filter(asset => status(asset) === 'Photo missing');

    return (
        <div className="mx-auto w-full max-w-xl flex-1 space-y-5 overflow-y-auto overscroll-contain p-4 sm:p-6">
            <div role="status">
                <h2 className="text-2xl font-black text-gray-900">{sent} of {round.items.length} {direct ? 'sent' : 'sent for review'}</h2>
                <p className="mt-1 text-sm text-gray-500">{sendingText(sending) || (direct ? 'Sent photos are now on their assets. One that could not reach OneDrive waits in Asset Approvals.' : 'Sent photos are now waiting in Asset Approvals.')}</p>
                {sending.signedOut && <button type="button" onClick={() => queue.retry()} className="min-h-[2.75rem] text-sm font-bold text-indigo-700 underline">Try again</button>}
            </div>
            <RefusedPhotos photos={sending.photos} onRetry={photo => queue.retry(photo.key)} onRetake={onRetake} onRemove={photo => { queue.remove(photo.key); if (round.items.some(item => item.id === photo.asset.id)) onChange(mark(round, photo.asset.id, SKIPPED)); }} />
            {missing.length > 0 && (
                <button type="button" onClick={() => onChange(again(round, missing.map(asset => asset.id)))} className={`${secondary} w-full`}>Take {missing.length} missing {missing.length === 1 ? 'photo' : 'photos'} again</button>
            )}
            {taken.length > 0 && (
                <section>
                    <h3 className="text-sm font-black text-gray-900">Photos taken ({taken.length})</h3>
                    <ul className="mt-2 divide-y divide-gray-100 rounded-lg border border-gray-200">
                        {taken.map(asset => (
                            <li key={asset.id} className="flex items-center justify-between gap-3 px-3 py-3 text-sm">
                                <span className="min-w-0"><span className="block break-words font-bold text-gray-900">{asset.name}</span><span className="font-mono text-xs text-gray-500">{asset.asset_tag}</span></span>
                                <span className={`shrink-0 text-xs font-bold ${status(asset) === 'Sent' ? 'text-emerald-700' : 'text-amber-700'}`}>{status(asset)}</span>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            {skipped.length > 0 && (
                <section>
                    <h3 className="text-sm font-black text-gray-900">Skipped ({skipped.length})</h3>
                    <ul className="mt-2 divide-y divide-gray-100 rounded-lg border border-gray-200">
                        {skipped.map(asset => <li key={asset.id} className="px-3 py-3 text-sm"><span className="block break-words font-bold text-gray-900">{asset.name}</span><span className="font-mono text-xs text-gray-500">{asset.asset_tag}</span></li>)}
                    </ul>
                    <button type="button" onClick={() => onChange(again(round, skipped.map(asset => asset.id)))} className={`${secondary} mt-3 w-full`}>Take the skipped photos</button>
                </section>
            )}
            <button type="button" onClick={onFinish} className={`${primary} w-full`}>Finish round</button>
        </div>
    );
}

/** One asset after another: which one to photograph is always on the screen, also over the live camera. */
export default function PhotoRound({ round, queue, sending, onChange, onRetake, onClose, onFinish }) {
    const { current, next, number, total } = placeInRound(round);
    const [shot, setShot] = useState(null); // { file, url, id }
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState('');
    const camera = useCamera(Boolean(current));
    const live = current && camera.state !== 'none';
    const checking = shot && shot.id === current?.id ? shot : null;

    useEffect(() => () => { if (shot) URL.revokeObjectURL(shot.url); }, [shot]);

    const show = file => {
        setProblem('');
        if (file) setShot({ file, url: URL.createObjectURL(file), id: current.id });
    };
    const takeLive = async () => {
        setBusy(true);
        const file = await camera.take().catch(() => null);
        setBusy(false);
        file ? show(file) : setProblem('The camera did not give a picture. Please try again.');
    };
    const use = async () => {
        setBusy(true);
        try {
            const key = await queue.add(current, checking.file);
            onChange(mark(round, current.id, key));
            setShot(null);
        } catch {
            setProblem('This photo could not be read. Please take it again.');
        }
        setBusy(false);
    };

    return (
        <Dialog open onClose={() => {}} className="relative z-[70]">
            <DialogPanel className="fixed inset-0 flex flex-col bg-white pt-[env(safe-area-inset-top)]">
                <header className="relative flex min-h-[3.5rem] items-center justify-between gap-3 border-b border-gray-200 px-4">
                    <div className="min-w-0">
                        <DialogTitle className="text-base font-black tabular-nums text-gray-900">{current ? `Photo ${number} of ${total}` : 'Photo round'}</DialogTitle>
                        {current && sendingText(sending) && <p role="status" className="truncate text-xs text-gray-500">{sendingText(sending)}</p>}
                    </div>
                    {!checking && <button type="button" onClick={onClose} className="min-h-[2.75rem] shrink-0 px-2 text-sm font-bold text-gray-700 underline">{current ? 'Pause' : 'Close'}</button>}
                    <div aria-hidden="true" className="absolute inset-x-0 bottom-0 h-1 bg-gray-200"><div className="h-full bg-indigo-600" style={{ width: `${((number - 1) / total) * 100}%` }} /></div>
                </header>

                {!current && <Summary round={round} queue={queue} sending={sending} onChange={onChange} onRetake={onRetake} onFinish={onFinish} />}

                {current && (
                    <>
                        <div className={`min-h-0 flex-1 ${live || checking ? 'photo-round-view' : 'overflow-y-auto'}`}>
                            {live || checking ? (
                                <>
                                    <div className="photo-round-name px-4 py-3">
                                        <AssetName asset={current} label={checking ? 'Is this the right asset?' : 'Take a photo of'} light />
                                    </div>
                                    <div className="relative min-h-0 min-w-0 flex-1">
                                        {live && <video ref={camera.video} playsInline muted className={`absolute inset-0 h-full w-full object-contain ${checking ? 'invisible' : ''}`} aria-label="Camera" />}
                                        {checking && <img src={checking.url} alt={`Photo of ${current.name}`} className="absolute inset-0 h-full w-full object-contain" />}
                                    </div>
                                </>
                            ) : (
                                <div className="mx-auto flex min-h-full max-w-xl flex-col justify-center p-6">
                                    <AssetName asset={current} label="Take a photo of" />
                                </div>
                            )}
                        </div>

                        <footer className="photo-round-buttons mx-auto w-full max-w-xl space-y-2 px-4 pb-[calc(env(safe-area-inset-bottom)+1rem)] pt-3">
                            {problem && <p role="alert" className="text-sm font-bold text-red-600">{problem}</p>}
                            {checking ? (
                                <div className="grid grid-cols-2 gap-2">
                                    <button type="button" disabled={busy} onClick={() => setShot(null)} className={secondary}>Retake</button>
                                    <button type="button" disabled={busy} onClick={use} className={primary}>{next ? 'Use and next' : 'Use photo'}</button>
                                </div>
                            ) : (
                                <>
                                    {live
                                        ? <button type="button" disabled={busy || camera.state !== 'on'} onClick={takeLive} className={`${primary} w-full`}>{camera.state === 'on' ? 'Take photo' : 'Opening camera…'}</button>
                                        : <AssetImageSourceButtons onSelect={show} />}
                                    <button type="button" disabled={busy} onClick={() => onChange(mark(round, current.id, SKIPPED))} className={`${secondary} w-full`}>Skip this asset</button>
                                </>
                            )}
                            <p className="truncate text-center text-xs text-gray-500">{next ? <>Next: {next.name} <span className="font-mono">{next.asset_tag}</span></> : 'This is the last one.'}</p>
                        </footer>
                    </>
                )}
            </DialogPanel>
        </Dialog>
    );
}
