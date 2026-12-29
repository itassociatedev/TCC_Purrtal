import React, { useEffect, useId, useState } from 'react';

/**
 * The people a shared asset belongs to. The server decides (App\Support\SharedTeam): the whole department in the
 * asset's branch. The leader can be chosen when there is more than one, or anyone when the team has none. A team leader cannot be left out.
 * excludedIds null means not loaded yet: the server answers with the ones saved for assetId.
 */
export default function SharedTeamField({ branch = '', department = '', leaderId = '', onLeaderChange, assetId, excludedIds = null, onExcludedChange, error }) {
    const selectId = useId();
    const [team, setTeam] = useState(null);
    const [problem, setProblem] = useState('');
    const [attempt, setAttempt] = useState(0);

    const unloaded = excludedIds === null;
    const excludedKey = (excludedIds || []).join(',');

    useEffect(() => setTeam(null), [branch, department]);

    useEffect(() => {
        let cancelled = false;
        setProblem('');
        if (!department) return undefined;

        const choice = unloaded ? { asset_id: assetId } : { excluded: excludedIds };
        window.axios.get(route('admin.assets.shared-team'), { params: { branch, department, ...choice } })
            .then(({ data }) => {
                if (cancelled) return;
                setTeam(data);
                onExcludedChange(data.excluded_ids);
                if (!data.leader_ids.includes(Number(leaderId))) onLeaderChange(data.leader_ids[0] || '');
            })
            .catch(failure => {
                if (cancelled) return;
                setProblem(failure.response?.data?.errors?.user_ids?.[0] || 'The team could not be loaded. Check the connection and try again.');
            });

        return () => { cancelled = true; };
    }, [branch, department, assetId, unloaded, excludedKey, attempt]);

    const isExcluded = member => (excludedIds || []).includes(member.id);
    const included = team ? team.members.filter(member => !isExcluded(member)) : [];
    const excluded = team ? team.members.filter(isExcluded) : [];
    const fixed = team ? team.members.filter(member => team.fixed_ids.includes(member.id)) : [];
    const leaders = included.filter(member => team.leader_ids.includes(member.id));
    const leader = leaders.find(member => member.id === Number(leaderId));

    return (
        <div className="space-y-3">
            <p className="text-xs text-gray-500">A shared asset belongs to the whole department in its branch, except the people you remove here. IT and Audit count in every branch.</p>

            {!department && <p className="text-sm text-gray-600">Choose a department to see who shares this asset.</p>}
            {department && !team && !problem && <p role="status" className="text-sm text-gray-500">Loading the team…</p>}
            {problem && (
                <p role="alert" className="text-sm text-red-600">
                    {problem} <button type="button" onClick={() => setAttempt(attempt + 1)} className="font-bold underline">Try again</button>
                </p>
            )}

            {team && team.members.length === 0 && (
                <p role="alert" className="text-sm text-red-600">This department has no active employees in this branch. Choose another branch or department.</p>
            )}

            {team && team.members.length > 0 && (
                <>
                    <div>
                        <label htmlFor={leaders.length > 1 ? selectId : undefined} className="mb-1 block text-sm font-medium text-gray-700">Shown as accountable</label>
                        {leaders.length > 1 ? (
                            <select id={selectId} value={leaderId || ''} onChange={event => onLeaderChange(Number(event.target.value))} className="w-full rounded-md border-gray-300 text-sm">
                                {leaders.map(member => <option key={member.id} value={member.id}>{member.name} - {member.position || 'No position'}</option>)}
                            </select>
                        ) : (
                            <p className="text-sm font-semibold text-gray-900">{leaders[0]?.name} - {leaders[0]?.position || 'No position'}</p>
                        )}
                    </div>
                    <div>
                        <p className="mb-1 text-sm font-medium text-gray-700">Everyone accountable ({included.length})</p>
                        <ul className="flex max-h-40 flex-wrap gap-2 overflow-y-auto">
                            {included.map(member => (
                                <li key={member.id} className="flex items-center rounded-full bg-indigo-50 px-1 text-xs text-indigo-700">
                                    <span className="px-1.5 py-1">{member.name}{member.id === (leader || leaders[0])?.id ? ' • shown' : ''}</span>
                                    {included.length > 1 && !team.fixed_ids.includes(member.id) && (
                                        <button
                                            type="button"
                                            aria-label={`Remove ${member.name}`}
                                            title={`Remove ${member.name}`}
                                            onClick={() => onExcludedChange([...excluded.map(({ id }) => id), member.id])}
                                            className="flex h-6 w-6 items-center justify-center rounded-full text-sm hover:bg-indigo-100"
                                        >
                                            ×
                                        </button>
                                    )}
                                </li>
                            ))}
                        </ul>
                        {fixed.length > 0 && (
                            <p className="mt-1 text-xs text-gray-500">{fixed.map(member => member.name).join(', ')} {fixed.length > 1 ? 'are team leaders' : 'is the team leader'} and cannot be removed.</p>
                        )}
                    </div>
                    {excluded.length > 0 && (
                        <div>
                            <p className="mb-1 text-sm font-medium text-gray-700">Not included ({excluded.length})</p>
                            <ul className="flex max-h-40 flex-wrap gap-2 overflow-y-auto">
                                {excluded.map(member => (
                                    <li key={member.id} className="flex items-center gap-2 rounded-full bg-gray-100 px-2.5 text-xs text-gray-700">
                                        <span className="py-1">{member.name}</span>
                                        <button
                                            type="button"
                                            aria-label={`Add back ${member.name}`}
                                            onClick={() => onExcludedChange(excluded.map(({ id }) => id).filter(id => id !== member.id))}
                                            className="py-1 font-semibold text-indigo-700 underline"
                                        >
                                            Add back
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </>
            )}

            {error && !problem && <p role="alert" className="text-sm text-red-600">{error}</p>}
        </div>
    );
}
