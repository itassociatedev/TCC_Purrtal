import React from 'react';
import SharedTeamField from '@/Components/Assets/SharedTeamField';

export default function AssetsAddAccountabilityFields({
    users = [],
    branch = '',
    department = '',
    accountabilityType = 'individual',
    userId = '',
    teamLeaderId = '',
    excludedIds = null,
    errors = {},
    onChange,
}) {
    const safeUsers = Array.isArray(users) ? users.filter(user => user?.id) : [];

    const handleTypeChange = type => {
        onChange({
            accountability_type: type,
            user_id: '',
            user_ids: [],
            team_leader_id: '',
            excluded_user_ids: null,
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
                <SharedTeamField
                    branch={branch}
                    department={department}
                    leaderId={teamLeaderId}
                    onLeaderChange={id => onChange({ team_leader_id: id })}
                    excludedIds={excludedIds}
                    onExcludedChange={ids => onChange({ excluded_user_ids: ids })}
                    error={errors.user_ids || errors.team_leader_id}
                />
            )}
        </div>
    );
}
