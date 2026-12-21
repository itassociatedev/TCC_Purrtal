import React, { useEffect, useMemo, useRef } from 'react';

const normalize = value => String(value ?? '').trim().toLowerCase();

const userBranches = user => [
    user?.branch?.name || user?.branch,
    user?.branch_name,
    ...(Array.isArray(user?.branches) ? user.branches.map(branch => branch?.name || branch) : []),
].map(normalize).filter(Boolean);

const userDepartment = user => normalize(user?.department?.name || user?.department);

const leaderPriority = user => {
    const position = normalize(user?.position?.name || user?.position);
    if (/team leader|\btl\b/.test(position)) return 0;
    if (/supervisor/.test(position)) return 1;
    if (/manager|\bhead\b/.test(position)) return 2;
    return 3;
};

const getLeaderCandidates = (users, leaderIds) => {
    const preferred = users.filter(user => leaderIds.has(Number(user.id)));
    return [...(preferred.length ? preferred : users)].sort((a, b) => leaderPriority(a) - leaderPriority(b));
};

export default function AssetsAddAccountabilityFields({
    users = [],
    leaderUserIds = [],
    branch = '',
    department = '',
    accountabilityType = 'individual',
    userId = '',
    userIds = [],
    teamLeaderId = '',
    errors = {},
    onChange,
}) {
    const safeUsers = Array.isArray(users) ? users.filter(user => user?.id) : [];
    const leaderIds = useMemo(() => new Set((leaderUserIds || []).map(Number)), [leaderUserIds]);
    const scopeRef = useRef(null);
    const selectedIds = (userIds || []).map(Number);
    const selectedUsers = safeUsers.filter(user => selectedIds.includes(Number(user.id)));
    const leaderCandidates = getLeaderCandidates(selectedUsers, leaderIds);

    useEffect(() => {
        if (accountabilityType !== 'shared') {
            scopeRef.current = null;
            return;
        }

        const branchName = normalize(branch);
        const departmentName = normalize(department);
        const scopeKey = `${branchName}|${departmentName}`;
        if (scopeRef.current === scopeKey) return;

        const previousScope = scopeRef.current;
        scopeRef.current = scopeKey;
        if (!branchName && !departmentName) {
            if (previousScope !== null) onChange({ user_ids: [], team_leader_id: '' });
            return;
        }

        const matchingUsers = safeUsers.filter(user => {
            const matchesBranch = !branchName || userBranches(user).includes(branchName);
            return matchesBranch && (!departmentName || userDepartment(user) === departmentName);
        });
        const matchingLeaders = getLeaderCandidates(matchingUsers, leaderIds);
        onChange({
            user_ids: matchingUsers.map(user => Number(user.id)),
            team_leader_id: matchingLeaders[0]?.id || '',
        });
    }, [accountabilityType, branch, department, safeUsers, leaderIds, onChange]);

    const handleTypeChange = type => {
        onChange({
            accountability_type: type,
            user_id: '',
            user_ids: [],
            team_leader_id: '',
        });
    };

    const addUser = event => {
        const id = Number(event.target.value);
        if (!id || selectedIds.includes(id)) return;
        const nextUsers = [...selectedUsers, safeUsers.find(user => Number(user.id) === id)].filter(Boolean);
        const nextLeaderId = selectedIds.includes(Number(teamLeaderId))
            ? teamLeaderId
            : getLeaderCandidates(nextUsers, leaderIds)[0]?.id || '';
        onChange({
            user_ids: [...selectedIds, id],
            team_leader_id: nextLeaderId,
        });
    };

    const removeUser = id => {
        const nextIds = selectedIds.filter(selectedId => selectedId !== Number(id));
        const nextUsers = safeUsers.filter(user => nextIds.includes(Number(user.id)));
        const nextLeaderId = Number(teamLeaderId) === Number(id)
            ? getLeaderCandidates(nextUsers, leaderIds)[0]?.id || ''
            : teamLeaderId;
        onChange({
            user_ids: nextIds,
            team_leader_id: nextLeaderId,
        });
    };

    return (
        <div className="space-y-3 rounded-lg border border-indigo-100 bg-indigo-50/40 p-4">
            <div>
                <p className="text-sm font-bold text-gray-800">Accountability Type</p>
                <div className="mt-2 flex flex-wrap gap-5 text-sm font-semibold text-gray-700">
                    <label className="flex items-center gap-2">
                        <input
                            type="radio"
                            name="asset-accountability-type"
                            checked={accountabilityType === 'individual'}
                            onChange={() => handleTypeChange('individual')}
                        />
                        Individual
                    </label>
                    <label className="flex items-center gap-2">
                        <input
                            type="radio"
                            name="asset-accountability-type"
                            checked={accountabilityType === 'shared'}
                            onChange={() => handleTypeChange('shared')}
                        />
                        Shared
                    </label>
                </div>
            </div>

            {accountabilityType === 'individual' ? (
                <div>
                    <label htmlFor="asset-personal-assignee" className="block text-xs font-bold text-gray-600">Assigned Employee</label>
                    <select
                        id="asset-personal-assignee"
                        value={userId || ''}
                        onChange={event => onChange({ user_id: event.target.value })}
                        className="mt-1 w-full rounded-md border-gray-300 text-sm"
                    >
                        <option value="">Unassigned</option>
                        {safeUsers.map(user => (
                            <option key={user.id} value={user.id}>
                                {user.name} — {user.department?.name || user.department || 'No department'}
                            </option>
                        ))}
                    </select>
                    {errors.user_id && <p role="alert" className="mt-1 text-xs font-bold text-red-600">{errors.user_id}</p>}
                </div>
            ) : (
                <div className="space-y-3">
                    <p className="text-xs text-gray-600">
                        Employees matching the selected branch and department scope are selected automatically. You can remove them or add employees from any department.
                    </p>
                    <p className="text-xs font-bold text-gray-600">Shared Employees *</p>
                    {selectedUsers.length ? (
                        <div className="flex max-h-36 flex-wrap gap-2 overflow-y-auto rounded-md border border-indigo-100 bg-white p-2">
                            {selectedUsers.map(user => (
                                <span key={user.id} className="inline-flex items-center gap-1 rounded-full bg-indigo-100 px-2 py-1 text-xs font-semibold text-indigo-800">
                                    {user.name}
                                    {Number(teamLeaderId) === Number(user.id) ? ' · team leader' : null}
                                    <button
                                        type="button"
                                        aria-label={`Remove ${user.name}`}
                                        onClick={() => removeUser(user.id)}
                                        className="ml-1 font-black text-red-600"
                                    >
                                        ×
                                    </button>
                                </span>
                            ))}
                        </div>
                    ) : (
                        <p className="rounded-md border border-dashed border-indigo-200 bg-white p-3 text-xs text-gray-500">
                            No employees selected. Choose a branch or department to auto-select employees or add them below.
                        </p>
                    )}

                    <label htmlFor="asset-shared-employee" className="block text-xs font-bold text-gray-600">Add an employee</label>
                    <select
                        id="asset-shared-employee"
                        value=""
                        onChange={addUser}
                        className="w-full rounded-md border-gray-300 text-sm"
                    >
                        <option value="">Choose an employee from any department…</option>
                        {safeUsers.filter(user => !selectedIds.includes(Number(user.id))).map(user => (
                            <option key={user.id} value={user.id}>
                                {user.name} — {user.department?.name || user.department || 'No department'}
                            </option>
                        ))}
                    </select>

                    <div>
                        <label htmlFor="asset-team-leader" className="block text-xs font-bold text-gray-600">Team Leader *</label>
                        <select
                            id="asset-team-leader"
                            value={teamLeaderId || ''}
                            onChange={event => onChange({ team_leader_id: event.target.value })}
                            className="mt-1 w-full rounded-md border-gray-300 text-sm"
                        >
                            <option value="">Select team leader</option>
                            {leaderCandidates.map(user => <option key={user.id} value={user.id}>{user.name}</option>)}
                        </select>
                    </div>

                    {(errors.user_ids || errors.team_leader_id) && (
                        <p role="alert" className="text-xs font-bold text-red-600">{errors.user_ids || errors.team_leader_id}</p>
                    )}
                </div>
            )}
        </div>
    );
}
