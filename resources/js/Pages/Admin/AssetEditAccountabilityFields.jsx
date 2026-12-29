import React from 'react';
import SharedTeamField from '@/Components/Assets/SharedTeamField';

const typeOf = asset => asset?.accountability_type || 'individual';

/** Accountability fields of a freshly opened edit form. Nothing about the holder is saved until changes_accountability is true. */
export const savedAccountability = asset => ({
    changes_accountability: false,
    accountability_type: typeOf(asset),
    user_id: asset?.user_id || '',
    team_leader_id: asset?.user_id || '',
    excluded_user_ids: null,
});

/**
 * Accountability Type on the Edit Asset form. The people of a shared asset stay as they are until someone asks to
 * change them, so an unrelated edit never moves the asset. The type is only saved together with a person or a team.
 * children: the employee picker, shown for individual accountability.
 */
export default function AssetEditAccountabilityFields({ asset, data, errors = {}, canAssign, onChange, children }) {
    const type = data.accountability_type;
    const holders = asset?.accountable_users || [];
    const shown = holders.find(user => user.pivot?.is_team_leader);
    const unlinkedName = !asset?.user_id && holders.length === 0 ? asset?.assigned_personnel : '';
    const movesTeam = (asset?.branch || '') !== (data.branch || '') || (asset?.department || '') !== (data.department || '');

    const chooseType = next => onChange(next === typeOf(asset)
        ? savedAccountability(asset)
        : { changes_accountability: true, accountability_type: next, user_id: '', team_leader_id: '', excluded_user_ids: null });

    return (
        <div className="space-y-3 rounded-lg border border-indigo-100 bg-indigo-50/40 p-4">
            <fieldset disabled={!canAssign}>
                <legend className="text-sm font-bold text-gray-800">Accountability Type</legend>
                <div className="mt-2 flex flex-wrap gap-5 text-sm font-semibold text-gray-700">
                    {['individual', 'shared'].map(option => (
                        <label key={option} className="flex items-center gap-2 capitalize">
                            <input type="radio" name="edit-accountability-type" checked={type === option} onChange={() => chooseType(option)} />
                            {option}
                        </label>
                    ))}
                </div>
            </fieldset>

            {unlinkedName && (
                <p className="text-xs text-gray-600">Recorded as <span className="font-bold">{unlinkedName}</span>, which is not linked to an employee account.</p>
            )}

            {type === 'individual' && (
                <>
                    {children}
                    {!data.user_id && !errors.user_id && <p className="text-xs text-gray-500">Nobody is accountable yet. Choose an employee, or choose Shared for the whole department.</p>}
                </>
            )}

            {type === 'shared' && data.changes_accountability && (
                <SharedTeamField
                    branch={data.branch}
                    department={data.department}
                    assetId={asset?.id}
                    leaderId={data.team_leader_id}
                    onLeaderChange={id => onChange({ team_leader_id: id })}
                    excludedIds={data.excluded_user_ids}
                    onExcludedChange={ids => onChange({ excluded_user_ids: ids })}
                    error={errors.user_ids || errors.team_leader_id}
                />
            )}

            {type === 'shared' && !data.changes_accountability && (
                <div className="text-sm text-gray-700">
                    {holders.length === 0 ? <p>Nobody is accountable yet.</p> : (
                        <p>
                            <span className="font-bold">{shown?.name || 'No one shown as accountable'}</span>
                            {holders.length > 1 && <span title={holders.map(user => user.name).join(', ')}> and {holders.length - (shown ? 1 : 0)} more</span>}
                        </p>
                    )}
                    {movesTeam && holders.length > 0 && <p className="mt-1 text-xs text-gray-500">Saving gives this asset to the team of the new branch and department.</p>}
                    {canAssign && <button type="button" onClick={() => onChange({ changes_accountability: true })} className="mt-2 text-xs font-bold text-indigo-700 underline">{holders.length ? 'Change people' : 'Choose the team'}</button>}
                </div>
            )}

            {errors.user_id && <p role="alert" className="text-xs font-bold text-red-600">{errors.user_id}</p>}
        </div>
    );
}
