import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import AssetSetField from '@/Components/Assets/AssetSetField';
import { LoadingImage } from '@/Components/Assets/Loading';
import SecondaryButton from '@/Components/SecondaryButton';
import { ISSUE_TYPE_LABELS } from '@/Components/Assets/StaffAssetActionModal';
import assetPhotoUrl, { photoSize } from '@/Utils/assetPhotoUrl';

const REQUEST_STATUS = {
    open: ['Open', 'bg-amber-50 text-amber-700 border-amber-200'],
    in_progress: ['In progress', 'bg-sky-50 text-sky-700 border-sky-200'],
    resolved: ['Resolved', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
    rejected: ['Rejected', 'bg-gray-100 text-gray-600 border-gray-200'],
};

const RELEASE_LABELS = { transferred: 'Transferred', returned: 'Returned', unassigned: 'Unassigned', archived: 'Archived', offboarded: 'Offboarded', import_reversed: 'Import reversed', removed_from_group: 'Removed from group', type_changed: 'Changed between individual and shared' };

const formatDate = (value) => {
    if (!value) return '-';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? '-' : date.toLocaleDateString('en-US', { month: 'short', day: '2-digit', year: 'numeric' });
};

const branchName = (branch) => {
    if (typeof branch !== 'string' || !branch.startsWith('{')) return branch;
    try { const parsed = JSON.parse(branch); return parsed.name || parsed.code; } catch { return branch; }
};

/** So the employee can tell which asset this is. The box keeps its height while the photo loads, so the text below stays still. */
function AssetPhoto({ src, fullSrc, name, tag }) {
    const [failed, setFailed] = useState(false);
    const [large, setLarge] = useState(false);

    if (failed) {
        return (
            <p role="status" className="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-600">
                The photo did not load.
                <button type="button" onClick={() => setFailed(false)} className="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-bold text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">Try again</button>
            </p>
        );
    }

    return (
        <>
            <button type="button" onClick={() => setLarge(true)} aria-label={`View the photo of ${name} larger`} className="relative mb-6 block w-full cursor-zoom-in rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2">
                <LoadingImage src={src} alt={`Photo of ${name}`} onError={() => setFailed(true)} className="h-56 w-full rounded-lg border border-gray-200 bg-gray-50 object-contain" />
                <span aria-hidden="true" className="absolute bottom-2 right-2 rounded-md bg-black/60 p-1.5 text-white">
                    <svg className="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7" /></svg>
                </span>
            </button>
            <Modal show={large} onClose={() => setLarge(false)} maxWidth="7xl">
                <LargePhoto src={src} fullSrc={fullSrc} name={name} tag={tag} onClose={() => setLarge(false)} />
            </Modal>
        </>
    );
}

/** Shows the photo that is already on the device at once, and the full one over it when it is in. If that one fails, the first stays.
 * Clicking zooms in on that spot, because a wide photo on an upright phone is hardly larger here than in the details window. */
function LargePhoto({ src, fullSrc, name, tag, onClose }) {
    const [sharp, setSharp] = useState(false);
    const [zoomedAt, setZoomedAt] = useState(null);
    const area = useRef(null);

    // The window around it stops touch and wheel moves when it cannot scroll itself. This area must still scroll and pinch.
    useEffect(() => {
        const element = area.current;
        const keep = event => event.stopPropagation();
        const moves = ['touchmove', 'wheel'];
        moves.forEach(move => element.addEventListener(move, keep, { passive: true }));
        return () => moves.forEach(move => element.removeEventListener(move, keep));
    }, []);

    useLayoutEffect(() => {
        if (!zoomedAt) return;
        const { scrollWidth, scrollHeight, clientWidth, clientHeight } = area.current;
        area.current.scrollTo(zoomedAt.x * scrollWidth - clientWidth / 2, zoomedAt.y * scrollHeight - clientHeight / 2);
    }, [zoomedAt]);

    const toggleZoom = event => {
        if (zoomedAt) return setZoomedAt(null);
        const box = event.currentTarget.getBoundingClientRect();
        // A click made with the keyboard has no position, so zoom in on the middle.
        setZoomedAt(event.detail ? { x: (event.clientX - box.left) / box.width, y: (event.clientY - box.top) / box.height } : { x: 0.5, y: 0.5 });
    };

    return (
        <div className="bg-black">
            <div className="flex items-center justify-between gap-4 py-2 pl-5 pr-2 text-white">
                <div className="min-w-0">
                    <h2 className="truncate text-sm font-bold">{name}</h2>
                    <p className="mt-0.5 font-mono text-xs text-gray-400">{tag}</p>
                </div>
                <button type="button" onClick={onClose} aria-label="Close the larger photo" className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-gray-300 hover:bg-white/10 hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-white">
                    <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="m6 6 12 12M18 6 6 18" /></svg>
                </button>
            </div>
            <div ref={area} className="h-[calc(100dvh-8rem)] overflow-auto overscroll-contain">
                <button type="button" onClick={toggleZoom} aria-label={zoomedAt ? 'Zoom out' : 'Zoom in'} className={`relative block focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-white ${zoomedAt ? 'h-[250%] w-[250%] cursor-zoom-out' : 'h-full w-full cursor-zoom-in'}`}>
                    <img src={src} alt={`Photo of ${name}`} className="absolute inset-0 h-full w-full object-contain" />
                    {fullSrc !== src && <img src={fullSrc} alt="" onLoad={() => setSharp(true)} className={`absolute inset-0 h-full w-full object-contain ${sharp ? '' : 'invisible'}`} />}
                </button>
            </div>
        </div>
    );
}

/** One asset the employee holds: its details, their accountability and the actions they can take. */
export default function MyAssetDetailsModal({ show, asset, assets = [], onOpen, onClose, onAction }) {
    const mine = asset?.my_accountability;
    const fullPhoto = assetPhotoUrl(asset);
    const photo = photoSize(fullPhoto, 'medium');
    const details = asset ? [
        ['Category', asset.category],
        ['Model No.', asset.model_no],
        ['Serial No.', asset.serial_no],
        ['Color', asset.color],
        ['Branch', branchName(asset.branch)],
        ['Department', asset.department],
        ['Area', asset.area],
        ['Warranty expires', asset.warranty_expiration ? formatDate(asset.warranty_expiration) : null],
    ] : [];

    return (
        <Modal show={show} onClose={onClose} maxWidth="2xl">
            {asset && (
                <div className="p-6">
                    <div className="mb-4 flex items-start justify-between gap-4 border-b border-gray-200 pb-4">
                        <div className="min-w-0">
                            <h2 className="break-words text-xl font-black text-gray-900">{asset.name}</h2>
                            <p className="mt-1 font-mono text-sm font-bold text-indigo-600">{asset.asset_tag}</p>
                        </div>
                        <span className="shrink-0 rounded-full border border-gray-200 bg-gray-50 px-3 py-1 text-xs font-bold text-gray-700">{asset.condition || 'Unknown'}</span>
                    </div>

                    <AssetSetField asset={asset} assets={assets} onOpen={onOpen} />

                    {photo && <AssetPhoto key={photo} src={photo} fullSrc={fullPhoto} name={asset.name} tag={asset.asset_tag} />}

                    <dl className="grid grid-cols-1 gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
                        {details.map(([label, value]) => (
                            <div key={label} className="flex justify-between gap-4 border-b border-gray-100 pb-2">
                                <dt className="text-gray-500">{label}</dt>
                                <dd className="text-right font-bold text-gray-900">{value || '-'}</dd>
                            </div>
                        ))}
                    </dl>
                    {asset.remarks && <p className="mt-3 whitespace-pre-line break-words text-sm text-gray-700"><span className="text-gray-500">Remarks: </span>{asset.remarks}</p>}

                {mine && (
                    <div className="my-accountability-panel mt-6 rounded-lg border border-indigo-100 bg-white p-5 space-y-4">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h4 className="text-[11px] font-black text-indigo-500 uppercase tracking-wider">Your accountability</h4>
                                <p className="mt-1 text-sm text-gray-800">
                                    {mine.type === 'shared' ? (mine.is_team_leader ? 'Shared — you are the team leader' : `Shared — leader: ${mine.leader_name || 'none yet'}`) : 'Individual'}
                                    {' · '}assigned {formatDate(mine.assigned_at)}
                                </p>
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <button type="button" disabled={mine.has_open_issue} title={mine.has_open_issue ? 'You already have an open issue report for this asset.' : undefined} onClick={() => onAction('issue')} className="rounded-md border border-rose-200 px-3 py-1.5 text-xs font-bold uppercase tracking-wider text-rose-700 hover:bg-rose-50 disabled:opacity-50">Report an issue</button>
                                {mine.can_request_return && (
                                    <button type="button" disabled={mine.has_open_return} title={mine.has_open_return ? 'You already asked to return this asset.' : undefined} onClick={() => onAction('return')} className="rounded-md border border-violet-200 px-3 py-1.5 text-xs font-bold uppercase tracking-wider text-violet-700 hover:bg-violet-50 disabled:opacity-50">Request return</button>
                                )}
                            </div>
                        </div>

                        {mine.type === 'shared' && mine.members?.length > 0 && (
                            <div>
                                <h5 className="text-[11px] font-black text-gray-400 uppercase tracking-wider mb-1">Holders</h5>
                                <ul className="flex flex-wrap gap-2">
                                    {mine.members.map(member => (
                                        <li key={member.name + String(member.is_team_leader)} className="rounded-full border border-gray-200 px-3 py-1 text-xs text-gray-700">
                                            {member.name}{member.is_you ? ' (you)' : ''}{member.is_team_leader ? ' · leader' : ''}
                                            
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}

                        {mine.requests?.length > 0 && (
                            <div>
                                <h5 className="text-[11px] font-black text-gray-400 uppercase tracking-wider mb-1">Your requests</h5>
                                <ul className="space-y-1">
                                    {mine.requests.map(request => {
                                        const [label, classes] = REQUEST_STATUS[request.status] || [request.status, REQUEST_STATUS.rejected[1]];
                                        return (
                                            <li key={request.id} className="text-xs text-gray-700 flex flex-wrap items-center gap-2">
                                                <span className={`px-2 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-widest ${classes}`}>{label}</span>
                                                <span>{request.kind === 'return' ? 'Return request' : `Issue · ${ISSUE_TYPE_LABELS[request.issue_type] || request.issue_type || 'Other'}`} · {formatDate(request.created_at)}</span>
                                                {request.ticket && <Link href={route('tickets.all', { selected_ticket: request.ticket.id })} className="font-bold text-indigo-700 hover:underline">Ticket {request.ticket.ticket_code}</Link>}
                                                {request.resolution_note && <span className="text-gray-500">— {request.resolution_note}</span>}
                                            </li>
                                        );
                                    })}
                                </ul>
                            </div>
                        )}

                        {mine.history?.length > 0 && (
                            <div>
                                <h5 className="text-[11px] font-black text-gray-400 uppercase tracking-wider mb-1">My history with this asset</h5>
                                <ul className="space-y-1 text-xs text-gray-700">
                                    {mine.history.map(row => (
                                        <li key={row.id}>
                                            {formatDate(row.assigned_at)} – {row.released_at ? formatDate(row.released_at) : 'now'}
                                            {' · '}{row.type}{row.is_team_leader ? ' (leader)' : ''}
                                            {row.released_at && row.release_reason ? ` · ${RELEASE_LABELS[row.release_reason] || row.release_reason}` : ''}
                                            {row.condition_on_return ? ` · returned ${row.condition_on_return}` : ''}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </div>
                )}

                    <div className="mt-6 flex justify-end">
                        <SecondaryButton type="button" onClick={onClose}>Close</SecondaryButton>
                    </div>
                </div>
            )}
        </Modal>
    );
}
