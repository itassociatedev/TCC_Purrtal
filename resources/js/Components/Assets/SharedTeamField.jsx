import React, { useEffect, useId, useState } from 'react';

/**
 * The people a shared asset belongs to. The server decides (App\Support\SharedTeam): the whole department in the
 * asset's branch. Only the leader can be chosen, and only when the team has more than one.
 */
export default function SharedTeamField({ branch = '', department = '', leaderId = '', onLeaderChange, error }) {
    const selectId = useId();
    const [team, setTeam] = useState(null);
    const [problem, setProblem] = useState('');
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        let cancelled = false;
        setTeam(null);
        setProblem('');
        if (!department) return undefined;

        window.axios.get(route('admin.assets.shared-team', { branch, department }))
            .then(({ data }) => {
                if (cancelled) return;
                setTeam(data);
                if (!data.leader_ids.includes(Number(leaderId))) onLeaderChange(data.leader_ids[0] || '');
            })
            .catch(failure => {
                if (cancelled) return;
                setProblem(failure.response?.data?.errors?.user_ids?.[0] || 'The team could not be loaded. Check the connection and try again.');
            });

        return () => { cancelled = true; };
    }, [branch, department, attempt]);

    const leaders = team ? team.members.filter(member => team.leader_ids.includes(member.id)) : [];
    const leader = leaders.find(member => member.id === Number(leaderId));

    return (
        <div className="space-y-3">
            <p className="text-xs text-gray-500">A shared asset belongs to the whole department in its branch. IT and Audit count in every branch.</p>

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
                        <p className="mb-1 text-sm font-medium text-gray-700">Everyone accountable ({team.members.length})</p>
                        <ul className="flex max-h-40 flex-wrap gap-2 overflow-y-auto">
                            {team.members.map(member => (
                                <li key={member.id} className="rounded-full bg-indigo-50 px-2 py-1 text-xs text-indigo-700">
                                    {member.name}{member.id === (leader || leaders[0])?.id ? ' • shown' : ''}
                                </li>
                            ))}
                        </ul>
                    </div>
                </>
            )}

            {error && !problem && <p role="alert" className="text-sm text-red-600">{error}</p>}
        </div>
    );
}
