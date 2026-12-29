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
    units = [],
    tags = [],
    onChange,
}) {
    const safeUsers = Array.isArray(users) ? users.filter(user => user?.id) : [];

    // With a quantity of 2 or more, each asset can have its own person. The server reads that from units[i].user_id.
    const ownPeople = units.length > 1 && units.some(unit => 'user_id' in unit);
    const setPeople = person => onChange({ units: units.map((unit, i) => ({ ...unit, user_id: person(unit, i) })) });
    const togglePeople = own => {
        if (own) onChange({ user_id: '', units: units.map(unit => ({ ...unit, user_id: userId || '' })) });
        else onChange({ user_id: units[0]?.user_id || '', units: units.map(({ user_id, ...unit }) => unit) });
    };
    const people = safeUsers.map(user => (
        <option key={user.id} value={user.id}>
            {user.name} — {user.department?.name || user.department || 'No department'}
        </option>
    ));

    const handleTypeChange = type => {
        onChange({
            accountability_type: type,
            user_id: '',
            user_ids: [],
            team_leader_id: '',
            excluded_user_ids: null,
            ...(ownPeople ? { units: units.map(({ user_id, ...unit }) => unit) } : {}),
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
                <div className="space-y-3">
                    {units.length > 1 && (
                        <label className="flex items-start gap-2 text-sm font-semibold text-gray-700">
                            <input type="checkbox" checked={ownPeople} onChange={event => togglePeople(event.target.checked)} className="mt-0.5 rounded border-gray-300" />
                            Give each asset its own person
                        </label>
                    )}
                    {ownPeople ? (
                        <ul className="max-h-80 space-y-3 overflow-y-auto pr-1" aria-label="Person of each asset">
                            {units.map((unit, i) => (
                                <li key={i}>
                                    <label htmlFor={`asset-person-${i}`} className="block font-mono text-xs font-bold text-gray-600">{tags[i] || `Asset ${i + 1}`}</label>
                                    <select id={`asset-person-${i}`} value={unit.user_id || ''} onChange={event => setPeople((row, at) => (at === i ? event.target.value : row.user_id ?? ''))} className="mt-1 w-full rounded-md border-gray-300 text-sm">
                                        <option value="">Unassigned</option>
                                        {people}
                                    </select>
                                    {errors[`units.${i}.user_id`] && <p role="alert" className="mt-1 text-xs font-bold text-red-600">{errors[`units.${i}.user_id`]}</p>}
                                </li>
                            ))}
                        </ul>
                    ) : <div>
                    <label htmlFor="asset-personal-assignee" className="block text-xs font-bold text-gray-600">Assigned Employee</label>
                    <select
                        id="asset-personal-assignee"
                        value={userId || ''}
                        onChange={event => onChange({ user_id: event.target.value })}
                        className="mt-1 w-full rounded-md border-gray-300 text-sm"
                    >
                        <option value="">Unassigned</option>
                        {people}
                    </select>
                    {errors.user_id && <p role="alert" className="mt-1 text-xs font-bold text-red-600">{errors.user_id}</p>}
                    </div>}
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
