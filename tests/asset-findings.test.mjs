import test from 'node:test';
import assert from 'node:assert/strict';
import { becomesBroken, reportedCondition, statusFor } from '../resources/js/Utils/assetFindings.mjs';

const conditions = ['Good', 'Broken', 'For Repair', 'Missing'];
const statuses = ['Assigned', 'In Storage', 'Maintenance', 'Inactive'];
const asset = { issue_type: 'damaged', condition: 'Good', asset_status: 'Assigned', held: true };

test('a report fills in the condition it describes', () => {
    assert.equal(reportedCondition(asset, conditions), 'Broken');
    assert.equal(reportedCondition({ ...asset, issue_type: 'stolen' }, conditions), 'Missing');
    assert.equal(reportedCondition({ ...asset, issue_type: 'other' }, conditions), 'Good');
    assert.equal(reportedCondition({ ...asset, condition: 'Obsolete' }, conditions), 'Obsolete');
    assert.equal(reportedCondition(asset, ['Good']), 'Good');
});

test('the status follows the condition', () => {
    assert.equal(statusFor('Broken', asset, statuses), 'Maintenance');
    assert.equal(statusFor('Missing', asset, statuses), 'Inactive');
    const broken = { ...asset, condition: 'Broken', asset_status: 'Maintenance' };
    assert.equal(statusFor('Good', broken, statuses), 'Assigned');
    assert.equal(statusFor('Good', { ...broken, held: false }, statuses), 'In Storage');
    assert.equal(statusFor('Broken', broken, statuses), 'Maintenance');
    assert.equal(statusFor('Water damage', asset, statuses), 'Assigned');
    assert.equal(statusFor('Broken', asset, ['Assigned']), 'Assigned');
});

test('only a change from working to broken asks for a picture', () => {
    assert.equal(becomesBroken('For Repair', 'Good'), true);
    assert.equal(becomesBroken('Broken', 'Defective'), false);
    assert.equal(becomesBroken('Missing', 'Good'), false);
});
